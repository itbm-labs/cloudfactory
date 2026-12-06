<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An environment of a project (docs/projects.md), for example "production" or "staging". It has
 * websites and database servers of the customer of the project, and its own shared variables.
 * The variables of the environment replace the variables of the project with the same name.
 */
#[Fillable(['project_id', 'name', 'environment'])]
// The API never gives the values of the shared variables.
#[Hidden(['environment'])]
class ProjectEnvironment extends Model
{
    use HasUlids;

    /**
     * The name of an environment: 1 to 40 lower-case letters, digits and "-". It starts with a
     * letter, and it ends with a letter or a digit.
     */
    public const NAME = '/^[a-z]([a-z0-9-]{0,38}[a-z0-9])?$/';

    /** A staging copy of a website goes to the environment with this name, when the project has one. */
    public const STAGING = 'staging';

    /** A preview of a pull request goes to the environment with this name, when the project has one. */
    public const PREVIEW = 'preview';

    protected function casts(): array
    {
        return ['environment' => 'encrypted:array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function websites(): HasMany
    {
        return $this->hasMany(Website::class)->orderBy('name');
    }

    public function databaseServers(): HasMany
    {
        return $this->hasMany(DatabaseServer::class)->orderBy('name');
    }

    /** The shared variables of the environment, by name. */
    public function variables(): array
    {
        $env = $this->environment ?? [];
        ksort($env);

        return $env;
    }
}
