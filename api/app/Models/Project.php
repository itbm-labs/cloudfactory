<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * A project of a customer (docs/projects.md). It groups the websites and the database servers of
 * one product in environments, for example "production", "staging" and "preview". Each website
 * of the project gets the shared variables of the project (App\Services\Projects\Variables).
 */
#[Fillable(['customer_id', 'name', 'description', 'environment'])]
// The API never gives the values of the shared variables.
#[Hidden(['environment'])]
class Project extends Model
{
    use HasUlids;

    /** The environments of a new project when the request gives none. */
    public const DEFAULT_ENVIRONMENTS = ['production'];

    /** The largest number of environments of a project. */
    public const MAX_ENVIRONMENTS = 20;

    protected function casts(): array
    {
        return [
            'environment' => 'encrypted:array',
            // The last file of the stack, with no values of the variables (docs/stacks.md). Only
            // App\Services\Stacks\Stacks writes it and stack_applied_at, with forceFill().
            'stack_source' => 'array',
            'stack_applied_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The environments, in the order that the customer made them. */
    public function environments(): HasMany
    {
        return $this->hasMany(ProjectEnvironment::class)->oldest()->orderBy('id');
    }

    public function websites(): HasManyThrough
    {
        return $this->hasManyThrough(Website::class, ProjectEnvironment::class);
    }

    public function databaseServers(): HasManyThrough
    {
        return $this->hasManyThrough(DatabaseServer::class, ProjectEnvironment::class);
    }

    /** The members that the stack of the project made (docs/stacks.md), in the order that it made them. */
    public function stackMembers(): HasMany
    {
        return $this->hasMany(StackMember::class)->oldest()->orderBy('id');
    }

    /** The shared variables of the project, by name. */
    public function variables(): array
    {
        $env = $this->environment ?? [];
        ksort($env);

        return $env;
    }
}
