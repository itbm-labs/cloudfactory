<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The dump of one database (docs/databases.md): an export that the users download, or a file
 * that a user sends to import it into the database. App\Services\DatabaseDumps makes it.
 */
#[Fillable([
    'database_id',
    'direction',
    'status',
    'file_name',
    'size_bytes',
    'received_bytes',
    'sha256',
    'replace',
    'path',
    'job_id',
    'error',
    'expires_at',
    'created_by',
])]
class DatabaseDump extends Model
{
    use HasUlids;

    /** The agent makes a dump and sends it to the panel. */
    public const EXPORT = 'export';

    /** A user sends a dump to the panel, and the agent loads it into the database. */
    public const IMPORT = 'import';

    /** Import: the client sends the file in parts. */
    public const UPLOADING = 'uploading';

    /** Import: the panel has the file. The user starts the import. */
    public const UPLOADED = 'uploaded';

    /** The job of the agent makes the dump, or loads it. */
    public const RUNNING = 'running';

    /** Export: the users can download the file until it expires. */
    public const READY = 'ready';

    /** Import: the agent loaded the dump. The panel removed the file. */
    public const IMPORTED = 'imported';

    /** The job failed. The panel removed the file. */
    public const FAILED = 'failed';

    /** The panel removed the file at the end of its time. */
    public const EXPIRED = 'expired';

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'received_bytes' => 'integer',
            'replace' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class, 'job_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
