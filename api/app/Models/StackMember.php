<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The link from a member of a stack to the project of the stack (docs/stacks.md): a website, a
 * database server or a network that the stack made. A second apply finds the member by its type
 * and its name in the file. An apply with "prune" removes only members with such a link, never
 * a member that a person made by hand. The link goes with its member (cascade).
 */
#[Fillable([
    'database_server_id',
    'name',
    'network_id',
    'project_id',
    'type',
    'website_id',
])]
class StackMember extends Model
{
    use HasUlids;

    public const WEBSITE = 'website';

    public const DATABASE_SERVER = 'databaseServer';

    public const NETWORK = 'network';

    public const TYPES = [self::WEBSITE, self::DATABASE_SERVER, self::NETWORK];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function databaseServer(): BelongsTo
    {
        return $this->belongsTo(DatabaseServer::class);
    }

    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** The website, the database server or the network of the link. */
    public function resource(): Website|DatabaseServer|Network|null
    {
        return match ($this->type) {
            self::WEBSITE => $this->website,
            self::DATABASE_SERVER => $this->databaseServer,
            default => $this->network,
        };
    }
}
