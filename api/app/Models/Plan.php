<?php

namespace App\Models;

use App\Plans\PlanFeatures;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * FR-202: a plan. A website and a database server each have a plan, and a customer has a plan.
 *
 * - "limits" are the limits of each website with the plan.
 * - "database_limits" are the limits of each database server with the plan: "vcpus",
 *   "memoryBytes" and "diskBytes".
 * - "databases" is the number of databases of each database server with the plan.
 * - "websites", "database_servers" and "dns_zones" are the numbers of websites, of database
 *   servers and of DNS zones of a customer with the plan.
 * - "networks" is the number of named networks of a customer, in addition to the network
 *   "default". 0 means that the customer has only "default".
 * - "features" are the switches and the limits of app/Plans/Features that the plan sets. Use
 *   allows() and limit(): they give the default value of a feature that the plan does not set.
 * - "reseller_id" is the reseller that made the plan. Only the customers below that reseller
 *   can have the plan (App\Plans\PlanAccess). Null: a plan of the provider.
 * - "server_group_id" is the server group of the new websites of the plan (App\Services\Placement).
 *   A plan of a reseller has none: it uses the group of the plan of the reseller
 *   (placementGroupId()).
 * - "wordpress_defaults" are the plugins and the theme of each new WordPress site of the plan
 *   (App\Plans\WordPressDefaults).
 */
#[Fillable([
    'database_limits',
    'database_servers',
    'databases',
    'dns_zones',
    'features',
    'limits',
    'mail_storage_bytes',
    'mailboxes',
    'name',
    'networks',
    'php_extensions',
    'reseller_id',
    'server_group_id',
    'websites',
    'wordpress_defaults',
])]
class Plan extends Model
{
    use HasFactory, HasUlids;

    /** The number of database servers of a customer, when a request for a new plan gives none. */
    public const DEFAULT_DATABASE_SERVERS = 3;

    /** The number of DNS zones of a customer, when a request for a new plan gives none. */
    public const DEFAULT_DNS_ZONES = 5;

    /** The total size of the mailboxes of a customer with a new plan: 10 GB. */
    public const DEFAULT_MAIL_STORAGE = 10 * 1024 ** 3;

    protected function casts(): array
    {
        return [
            'database_limits' => 'array',
            'database_servers' => 'integer',
            'dns_zones' => 'integer',
            'features' => 'array',
            'limits' => 'array',
            'mail_storage_bytes' => 'integer',
            'networks' => 'integer',
            'php_extensions' => 'array',
            'wordpress_defaults' => 'array',
        ];
    }

    /** Each plan has limits for its database servers, also a plan from a request with none. */
    protected static function booted(): void
    {
        static::saving(function (Plan $plan) {
            $plan->fillDefaults();
        });
    }

    /**
     * Gives the values of a new plan to the fields that have no value. The check of a plan of a
     * reseller (App\Plans\ResellerPlanFit) uses it, so that it checks the values that the plan
     * gets.
     */
    public function fillDefaults(): static
    {
        $this->database_servers ??= self::DEFAULT_DATABASE_SERVERS;
        $this->dns_zones ??= self::DEFAULT_DNS_ZONES;
        $this->networks ??= 0;
        $this->mail_storage_bytes ??= self::DEFAULT_MAIL_STORAGE;
        $this->database_limits ??= self::defaultDatabaseLimits($this->limits ?? []);

        return $this;
    }

    /** True when the switch of the plan is on, for example allows('terminal'). */
    public function allows(string $key): bool
    {
        return (bool) $this->feature($key);
    }

    /** The value of a limit of the plan, for example limit('storage_buckets'). */
    public function limit(string $key): int
    {
        return (int) $this->feature($key);
    }

    /** The value of a switch or a limit of the plan, or its default value. */
    public function feature(string $key): bool|int
    {
        PlanFeatures::get($key);

        return PlanFeatures::values($this->features)[$key];
    }

    public function websites(): HasMany
    {
        return $this->hasMany(Website::class);
    }

    /** The reseller that made the plan, or null for a plan of the provider. */
    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'reseller_id');
    }

    /** The server group of the new websites of the plan, or null for each server that is not reserved. */
    public function serverGroup(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class);
    }

    /**
     * The server group that gets the new websites of the plan, or null. A plan of a reseller
     * uses the group of the plan of the reseller, and so on up to a plan of the provider: a
     * reseller cannot put websites on servers that its own plan does not give it.
     */
    public function placementGroupId(): ?string
    {
        $plan = $this;
        $seen = [];
        while ($plan !== null && $plan->reseller_id !== null && ! isset($seen[$plan->id])) {
            $seen[$plan->id] = true;
            $plan = Customer::find($plan->reseller_id)?->plan;
        }

        return $plan?->reseller_id === null ? $plan?->server_group_id : null;
    }

    /** The database servers that have this plan. */
    public function databaseServers(): HasMany
    {
        return $this->hasMany(DatabaseServer::class);
    }

    /**
     * The limits of a database server when a request gives none: the vCPUs of a website, the
     * half of its memory and the half of its disk space, and not less than a database server
     * needs.
     *
     * @param  array<string, mixed>  $limits  The limits of a website.
     * @return array{vcpus: float, memoryBytes: int, diskBytes: int}
     */
    public static function defaultDatabaseLimits(array $limits): array
    {
        return [
            'vcpus' => (float) ($limits['vcpus'] ?? 1),
            'memoryBytes' => max(DatabaseServer::MIN_MEMORY, intdiv((int) ($limits['memoryBytes'] ?? 0), 2)),
            'diskBytes' => max(DatabaseServer::MIN_DISK, intdiv((int) ($limits['diskBytes'] ?? 0), 2)),
        ];
    }
}
