<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last vulnerability scan of one version of an image (App\Services\ImageScans): an image of
 * a registry and its digest, or the image that a deploy built for a release. The agent scans
 * the image with Grype as the Unix user of a website that runs it.
 */
#[Fillable([
    'image_id',
    'release_id',
    'digest',
    'customer_id',
    'website_id',
    'agent_job_id',
    'trigger',
    'state',
    'counts',
    'total',
    'fixable',
    'exploited',
    'findings',
    'truncated',
    'distro',
    'scanner',
    'database_built_at',
    'error',
    'started_at',
    'scanned_at',
])]
class ImageScan extends Model
{
    use HasUlids;

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const MANUAL = 'manual';

    public const SCHEDULED = 'scheduled';

    protected function casts(): array
    {
        return [
            'counts' => 'array',
            'findings' => 'array',
            'truncated' => 'boolean',
            'total' => 'integer',
            'fixable' => 'integer',
            'exploited' => 'integer',
            'database_built_at' => 'datetime',
            'started_at' => 'datetime',
            'scanned_at' => 'datetime',
        ];
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}
