<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of servers (docs/server-groups.md). A plan with a group puts its new websites only on
 * the servers of the group. "placement" selects the server in the group (App\Services\Placement).
 * Only the plans with a reserved group can use the servers of that group.
 */
#[Fillable([
    'description',
    'name',
    'placement',
    'reserved',
])]
class ServerGroup extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'reserved' => 'boolean',
        ];
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /** The plans whose new websites go to the servers of this group. */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }
}
