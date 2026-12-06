<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An S3 bucket in a storage instance (docs/storage.md). Its name is unique in the panel: the
 * edge proxy of the storage server finds the storage instance of a request from the name. The
 * buckets are private: only a key with a grant for the bucket can use it.
 */
#[Fillable(['customer_id', 'storage_instance_id', 'name', 'status'])]
class StorageBucket extends Model
{
    use HasUlids;

    /** The agent makes the bucket. */
    public const CREATING = 'creating';

    public const READY = 'ready';

    /** The agent could not make the bucket. */
    public const FAILED = 'failed';

    /** The agent removes the bucket and its objects. */
    public const REMOVING = 'removing';

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function storageInstance(): BelongsTo
    {
        return $this->belongsTo(StorageInstance::class);
    }
}
