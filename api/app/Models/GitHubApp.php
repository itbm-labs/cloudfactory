<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The GitHub App of the panel (docs/github-app.md). The panel has at most one app. The private
 * key, the client secret and the webhook secret are encrypted, and no answer of the API has
 * them. The service with the same short name (App\Services\Git\GitHubApp) calls GitHub.
 */
#[Fillable(['app_id', 'slug', 'name', 'owner_login', 'owner_type', 'html_url', 'client_id', 'client_secret', 'private_key', 'webhook_secret', 'permissions', 'events', 'created_by'])]
#[Hidden(['client_secret', 'private_key', 'webhook_secret'])]
class GitHubApp extends Model
{
    use HasUlids;

    protected $table = 'github_apps';

    protected function casts(): array
    {
        return [
            'app_id' => 'integer',
            'client_secret' => 'encrypted',
            'private_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'permissions' => 'array',
            'events' => 'array',
        ];
    }

    /** The app of the panel, or null. */
    public static function current(): ?self
    {
        return self::query()->orderBy('created_at')->first();
    }

    public function installations(): HasMany
    {
        return $this->hasMany(GitHubInstallation::class, 'github_app_id');
    }

    /** The page on GitHub where a user installs the app on a GitHub account. */
    public function installUrl(): string
    {
        return 'https://github.com/apps/'.rawurlencode($this->slug).'/installations/new';
    }

    /** The settings page of the app on GitHub. */
    public function settingsUrl(): string
    {
        return $this->owner_type === 'Organization'
            ? 'https://github.com/organizations/'.rawurlencode($this->owner_login).'/settings/apps/'.rawurlencode($this->slug)
            : 'https://github.com/settings/apps/'.rawurlencode($this->slug);
    }
}
