<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The app of a website, from an app pack (docs/packs.md#the-app-contract-cf-app1). The panel
 * installs it with a chain of jobs (App\Services\Apps\Apps).
 */
#[Hidden(['pending_install'])]
#[Fillable([
    'admin_path',
    'admin_user',
    'app_version',
    'backup',
    'cron',
    'database_id',
    'engine',
    'error',
    'installed_at',
    'manifest_sha256',
    'name',
    'pack_id',
    'pack_version',
    'pending_install',
    'restore',
    'runtime',
    'secrets',
    'slug',
    'start',
    'status',
    'website_id',
])]
class WebsiteApp extends Model
{
    use HasUlids;

    public const INSTALLING = 'installing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $attributes = ['status' => self::INSTALLING, 'admin_path' => '/'];

    protected function casts(): array
    {
        return [
            'backup' => 'array',
            'cron' => 'array',
            'installed_at' => 'datetime',
            'pending_install' => 'encrypted:array',
            'restore' => 'array',
            'secrets' => 'encrypted:array',
        ];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(Pack::class);
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }
}
