<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account at a secret manager (docs/secret-managers.md): HashiCorp Vault or OpenBao,
 * Infisical or Doppler. The environment variables of websites, projects and environments can
 * point to a secret in it (SecretRef). Each account belongs to one customer: a reference can
 * read each secret that the credentials of the account can read, so the account is not shared
 * with a different customer.
 */
#[Fillable(['customer_id', 'kind', 'name', 'address', 'credentials', 'settings', 'private_address', 'checked_at', 'check_error'])]
#[Hidden(['credentials'])]
class SecretAccount extends Model
{
    use HasUlids;

    /** HashiCorp Vault or OpenBao, with the KV secrets engine version 2. */
    public const VAULT = 'vault';

    public const INFISICAL = 'infisical';

    public const DOPPLER = 'doppler';

    public const KINDS = [self::DOPPLER, self::INFISICAL, self::VAULT];

    /** The name of each kind for a user. */
    public const KIND_NAMES = [self::DOPPLER => 'Doppler', self::INFISICAL => 'Infisical', self::VAULT => 'HashiCorp Vault'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'private_address' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function refs(): HasMany
    {
        return $this->hasMany(SecretRef::class);
    }

    /** True when the websites and the projects of the customer can use this account. */
    public function usableBy(string $customerId): bool
    {
        return $this->customer_id === $customerId;
    }

    /** A setting that is not secret, for example the KV mount of Vault. */
    public function setting(string $key, string $default = ''): string
    {
        return (string) ($this->settings[$key] ?? $default);
    }
}
