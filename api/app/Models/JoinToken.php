<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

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
}
