<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * FR-1201: a token for "install.sh --join". The new server gets the server group and the
 * location of its token.
 */
#[Fillable([
    'expires_at',
    'location',
    'server_group_id',
    'token_hash',
    'used_at',
])]
class JoinToken extends Model
{
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /**
     * Makes a token for "install.sh --join". The panel keeps only its SHA-256 hash.
     *
     * @return array{0: self, 1: string} The record and the token.
     */
    public static function issue(CarbonInterface $expiresAt, ?string $serverGroupId = null, ?string $location = null): array
    {
        $token = 'cfj_'.Str::random(32);
        $join = self::create([
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
            'server_group_id' => $serverGroupId,
            'location' => ($location ?? '') !== '' ? $location : null,
        ]);

        return [$join, $token];
    }
}
