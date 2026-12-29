<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G15: a deleted website that a user can restore while its backups stay. "record" has the
 * website, its domains, databases, database users, cron jobs and snapshots, from the time of
 * the removal (App\Services\WebsiteRebuild::record). "rebuild" is the state of a restore that
 * started: null before the restore.
 */
#[Hidden(['record'])]
#[Fillable(['id', 'customer_id', 'server_id', 'name', 'kind', 'record', 'rebuild', 'deleted_at', 'remove_after'])]
class DeletedWebsite extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'record' => 'encrypted:array',
            'rebuild' => 'array',
            'deleted_at' => 'datetime',
            'remove_after' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
