<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An environment variable whose value is in a secret manager (docs/secret-managers.md). It has
 * one owner: a website, a project, an environment of a project, or the Git source of a website
 * (a secret of the build commands). It goes with its owner. The panel reads the value each time
 * that it sends a job that uses the variable, and keeps no copy.
 *
 * - "path" is the path of the secret: the KV path in Vault, the folder in Infisical ("/" when
 *   empty), or "PROJECT/CONFIG" in Doppler (empty for the project and the config of the token).
 * - "key" is the field of the KV secret in Vault, or the name of the secret in Infisical and
 *   Doppler.
 */
#[Fillable(['secret_account_id', 'website_id', 'project_id', 'project_environment_id', 'git_source_id', 'name', 'path', 'key'])]
class SecretRef extends Model
{
    use HasUlids;

    public function account(): BelongsTo
    {
        return $this->belongsTo(SecretAccount::class, 'secret_account_id');
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(ProjectEnvironment::class, 'project_environment_id');
    }

    public function gitSource(): BelongsTo
    {
        return $this->belongsTo(GitSource::class);
    }

    /**
     * The references that a user set. Not the copies on the previews that get the variables and
     * the build secrets of their website: the panel copies them again before each deploy of the
     * preview, and the user cannot change them (docs/secret-managers.md).
     */
    public function scopeOwn(Builder $query): void
    {
        $copies = Preview::query()->whereNotNull('preview_website_id')
            ->whereIn('website_id', GitSource::where('preview_environment', true)->select('website_id'))
            ->select('preview_website_id');
        $query->where(fn (Builder $q) => $q->whereNull('website_id')->orWhereNotIn('website_id', $copies))
            ->where(fn (Builder $q) => $q->whereNull('git_source_id')->orWhereNotIn('git_source_id', GitSource::whereIn('website_id', $copies)->select('id')));
    }

    /** The name of the owner for a message, for example "shop.acme.example" or "the project Shop". */
    public function ownerName(): string
    {
        return match (true) {
            $this->website_id !== null => (string) $this->website?->name,
            $this->project_id !== null => "the project {$this->project?->name}",
            $this->project_environment_id !== null => "the environment {$this->environment?->name} of {$this->environment?->project?->name}",
            default => "the build secrets of {$this->gitSource?->website?->name}",
        };
    }

    /** The reference for the API: no value, only where the value is. */
    public function present(): array
    {
        return [
            'name' => $this->name,
            'accountId' => $this->secret_account_id,
            'accountName' => $this->account?->name,
            'kind' => $this->account?->kind,
            'path' => $this->path,
            'key' => $this->key,
        ];
    }
}
