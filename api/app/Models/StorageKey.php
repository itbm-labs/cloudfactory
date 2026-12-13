<?php

namespace App\Models;

use App\Validation\InputRules;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An S3 key of a storage instance (docs/storage.md#the-keys): an access key ID and a secret
 * key. The key can use only the buckets of its grants. The panel shows the secret key one time
 * only. It keeps the secret key encrypted, because the agent writes all keys of the storage
 * instance each time that a key changes.
 *
 * The key of a website (website_id) has a write grant for the bucket of the website. The panel
 * gives it to the website in its environment variables while the key is active.
 */
#[Fillable(['customer_id', 'storage_instance_id', 'name', 'access_key', 'secret_key', 'status', 'version', 'website_id'])]
#[Hidden(['secret_key'])]
class StorageKey extends Model
{
    use HasUlids;

    /** The agent did not write the key yet. */
    public const PENDING = 'pending';

    /** The storage instance has the key. */
    public const ACTIVE = 'active';

    /** The agent could not write the key. */
    public const FAILED = 'failed';

    /** The agent removes the key. The key operates until the agent wrote the other keys. */
    public const REMOVING = 'removing';

    /** The access levels of a grant. "read" can read and list. "write" can also write and delete objects. */
    public const ACCESS = ['read', 'write'];

    /** The largest number of keys of a storage instance. */
    public const MAX = InputRules::MAX_STORAGE_KEYS;

    protected function casts(): array
    {
        return ['secret_key' => 'encrypted', 'version' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function storageInstance(): BelongsTo
    {
        return $this->belongsTo(StorageInstance::class);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /** The buckets that the key can use, with the access level in "access". */
    public function buckets(): BelongsToMany
    {
        return $this->belongsToMany(StorageBucket::class, 'storage_key_grants')->withPivot('access');
    }
}
