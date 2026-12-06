<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A server that the panel made at a cloud provider (App\Services\ServerProviders\ProviderServers).
 * It waits until its agent joins the panel with its join token. Then it has the server of the
 * panel, and it goes with that server.
 */
#[Fillable([
    'addresses',
    'checked_at',
    'console_url',
    'error',
    'expires_at',
    'image',
    'join_token_id',
    'joined_at',
    'location',
    'name',
    'provider_id',
    'provider_state',
    'roles',
    'server_id',
    'server_provider_account_id',
    'server_type',
    'spec',
    'state',
])]
class ProviderServer extends Model
{
    use HasUlids;

    /** The panel asked the provider for the server, and has no ID at the provider yet. */
    public const CREATING = 'creating';

    /** The provider has the server, and the panel waits for its agent. */
    public const JOINING = 'joining';

    public const JOINED = 'joined';

    /** The server did not join in time. Its join token does not work any more. */
    public const FAILED = 'failed';

    /** The states of a server that waits for its agent. */
    public const WAITING = [self::CREATING, self::JOINING];

    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'spec' => 'array',
            'addresses' => 'array',
            'expires_at' => 'datetime',
            'checked_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ServerProviderAccount::class, 'server_provider_account_id');
    }

    public function joinToken(): BelongsTo
    {
        return $this->belongsTo(JoinToken::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * True when a server at a provider that did not join has the name. The name is not in the
     * list of servers yet, but the server joins with it.
     */
    public static function reserves(string $name, ?self $except = null): bool
    {
        return self::whereNull('server_id')->where('name', $name)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists();
    }
}
