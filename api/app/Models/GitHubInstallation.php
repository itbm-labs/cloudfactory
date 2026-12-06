<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A GitHub account of a customer: an installation of the GitHub App of the panel on a GitHub
 * user or organisation (docs/github-app.md). One installation belongs to one customer. The
 * panel makes a row only after it verified that the GitHub user who connected the account
 * controls the account (GitHubApp::userInstallation). The table has no secret.
 */
#[Fillable(['github_app_id', 'customer_id', 'installation_id', 'account_id', 'account_login', 'account_type', 'repository_selection', 'state', 'connected_by'])]
class GitHubInstallation extends Model
{
    use HasUlids;

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const REMOVED = 'removed';

    /** The most installations of one customer. */
    public const MAX_PER_CUSTOMER = 20;

    protected $table = 'github_installations';

    protected function casts(): array
    {
        return ['installation_id' => 'integer', 'account_id' => 'integer'];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(GitHubApp::class, 'github_app_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function gitSources(): HasMany
    {
        return $this->hasMany(GitSource::class, 'github_installation_id');
    }

    public function isActive(): bool
    {
        return $this->state === self::ACTIVE;
    }

    /** The page on GitHub where the account selects the repositories of the app. */
    public function settingsUrl(): string
    {
        return $this->account_type === 'Organization'
            ? 'https://github.com/organizations/'.rawurlencode($this->account_login).'/settings/installations/'.$this->installation_id
            : 'https://github.com/settings/installations/'.$this->installation_id;
    }
}
