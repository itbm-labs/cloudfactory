<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G04: the recovery of a lost server (App\Services\ServerRecoveries). "plan" has the IDs of the
 * parts of the lost server, and the password hash of each mailbox until the mail server has it.
 */
#[Fillable(['server_id', 'server_name', 'target_server_id', 'mail_server_id', 'storage_server_id', 'plan', 'state', 'step', 'jobs', 'failed', 'error', 'notes', 'created_by', 'finished_at'])]
class ServerRecovery extends Model
{
    use HasUlids;

    public const RUNNING = 'running';

    public const FAILED = 'failed';

    public const COMPLETE = 'complete';

    protected function casts(): array
    {
        return [
            'plan' => 'encrypted:array',
            'jobs' => 'array',
            'failed' => 'array',
            'notes' => 'array',
            'finished_at' => 'datetime',
        ];
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'target_server_id');
    }

    public function mailServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'mail_server_id');
    }

    public function storageServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'storage_server_id');
    }
}
