<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A storage instance (docs/storage.md): one SeaweedFS process of one customer on one storage
 * server. It has its own Unix user, its own gVisor sandbox and its own disk limit, as a database
 * server has. Thus a customer cannot read the buckets or use the disk space of a different
 * customer, also when SeaweedFS has a fault in its access control.
 *
 * Only the S3 API of the process is open, on a port of the private service address of the
 * server. The edge proxy sends the requests for the storage host name of the server to it.
 *
 * The panel key is an S3 key of the panel in each storage instance (docs/storage.md#the-panel-key).
 * The panel makes it with the storage instance. The agent gives it List, Read, Tagging and
 * Write on all buckets of the storage instance. The panel lists and removes objects and signs
 * links with it. The API never gives it.
 */
#[Fillable(['customer_id', 'server_id', 'port', 'limits', 'status', 'keys_version', 'panel_access_key', 'panel_secret_key'])]
#[Hidden(['panel_access_key', 'panel_secret_key'])]
class StorageInstance extends Model
{
    use HasUlids;

    /** The agent makes the storage instance, or starts it for the first time. */
    public const STARTING = 'starting';

    public const RUNNING = 'running';

    /** The agent could not make the storage instance. */
    public const FAILED = 'failed';

    /** The agent removes the storage instance and its data. */
    public const REMOVING = 'removing';

    /**
     * The ports of the storage instances on the private service address of a server: 18000 to
     * 18999. The agent has the same values (quadlet.StorageFirstPort and quadlet.StoragePorts).
     */
    public const FIRST_PORT = 18000;

    public const PORTS = 1000;

    /** The smallest limits of a storage instance: 256 MB of memory and 1 GB of disk space. */
    public const MIN_MEMORY = 256 * 1024 ** 2;

    public const MIN_DISK = 1024 ** 3;

    protected function casts(): array
    {
        return ['keys_version' => 'integer', 'limits' => 'array', 'panel_secret_key' => 'encrypted', 'port' => 'integer'];
    }

    protected static function booted(): void
    {
        // The panel key of a new storage instance: "CP" and 18 capital letters and digits, and
        // a secret key of 40 letters and digits. The keys of the customers start with "CF".
        static::creating(function (StorageInstance $instance) {
            if ($instance->panel_access_key === null) {
                do {
                    $id = 'CP'.strtoupper(Str::random(18));
                } while (self::where('panel_access_key', $id)->exists());
                $instance->panel_access_key = $id;
            }
            $instance->panel_secret_key ??= Str::random(40);
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The storage server that has the process. */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function buckets(): HasMany
    {
        return $this->hasMany(StorageBucket::class);
    }

    public function storageKeys(): HasMany
    {
        return $this->hasMany(StorageKey::class);
    }

    /** The storage instance as the agent gets it. */
    public function forAgent(): array
    {
        return [
            'id' => $this->id,
            'customer' => $this->customer_id,
            'port' => $this->port,
            'limits' => [
                'vcpus' => (float) ($this->limits['vcpus'] ?? 0),
                'memoryBytes' => (int) ($this->limits['memoryBytes'] ?? 0),
                'diskBytes' => (int) ($this->limits['diskBytes'] ?? 0),
            ],
        ];
    }
}
