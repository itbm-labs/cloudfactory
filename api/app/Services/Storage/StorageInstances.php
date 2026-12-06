<?php

namespace App\Services\Storage;

use App\Models\Customer;
use App\Models\Server;
use App\Models\StorageInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules for the storage instances (docs/storage.md): the server that gets a new storage
 * instance, its port and its limits.
 */
class StorageInstances
{
    /**
     * The limits of a new storage instance when the administrator sets none: 1 vCPU, 512 MB of
     * memory and 10 GB of disk space. SeaweedFS 4.55 with one volume server uses approximately
     * 150 MB of memory with no load (not measured on a real server).
     */
    public const DEFAULT_LIMITS = ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * 1024 ** 3];

    /**
     * Makes the record of a new storage instance. The caller sends it to the agent with
     * SetStorageInstance.
     *
     * @param  array{vcpus: float|int, memoryBytes: int, diskBytes: int}|null  $limits
     *
     * @throws ValidationException
     */
    public static function make(Customer $customer, Server $server, ?array $limits = null): StorageInstance
    {
        StorageServers::checkReady($server, 'serverId');

        return DB::transaction(function () use ($customer, $server, $limits) {
            // The lock on the server row stops two requests from getting the same port at the
            // same time. The unique index stops a second instance of the customer.
            Server::whereKey($server->id)->lockForUpdate()->first();
            if (StorageInstance::where(['customer_id' => $customer->id, 'server_id' => $server->id])->exists()) {
                throw ValidationException::withMessages(['customerId' => "{$customer->name} has a storage instance on the server {$server->name}. A customer has one storage instance on each storage server."]);
            }
            $port = self::freePort($server->id);
            if ($port === null) {
                throw ValidationException::withMessages(['serverId' => "The server {$server->name} has ".StorageInstance::PORTS.' storage instances. Select a different storage server.']);
            }

            return StorageInstance::create([
                'customer_id' => $customer->id,
                'server_id' => $server->id,
                'port' => $port,
                'limits' => $limits ?? self::DEFAULT_LIMITS,
                'status' => StorageInstance::STARTING,
            ]);
        });
    }

    /** The smallest free port on a server, or null. The caller holds the lock on the server. */
    public static function freePort(string $serverId): ?int
    {
        $used = StorageInstance::where('server_id', $serverId)->pluck('port')->all();
        for ($port = StorageInstance::FIRST_PORT; $port < StorageInstance::FIRST_PORT + StorageInstance::PORTS; $port++) {
            if (! in_array($port, $used, true)) {
                return $port;
            }
        }

        return null;
    }

    /**
     * The storage server that gets a new storage instance when the request selects none: the
     * ready storage server with the smallest total disk limit of its storage instances.
     *
     * @throws ValidationException
     */
    public static function host(Customer $customer): Server
    {
        $servers = Server::whereJsonContains('roles', 'storage')->where('storage_status', 'running')->orderBy('name')->get()
            ->filter(fn (Server $s) => StorageServers::ready($s))
            ->reject(fn (Server $s) => StorageInstance::where(['customer_id' => $customer->id, 'server_id' => $s->id])->exists());
        if ($servers->isEmpty()) {
            throw ValidationException::withMessages(['serverId' => 'No storage server can get a storage instance for this customer. Set up storage on a server with the storage role first.']);
        }

        return $servers->sortBy(fn (Server $s) => StorageInstance::where('server_id', $s->id)->get()->sum(fn ($i) => (int) ($i->limits['diskBytes'] ?? 0)))->first();
    }

    /** Only an administrator sets the limits. */
    public static function limitRules(): array
    {
        return [
            'limits' => ['sometimes', 'array'],
            'limits.vcpus' => ['required_with:limits', 'numeric', 'gt:0', 'max:1024'],
            'limits.memoryBytes' => ['required_with:limits', 'integer', 'min:'.StorageInstance::MIN_MEMORY],
            'limits.diskBytes' => ['required_with:limits', 'integer', 'min:'.StorageInstance::MIN_DISK],
        ];
    }

    /** @param  array<string, mixed>  $limits */
    public static function limits(array $limits): array
    {
        return ['vcpus' => (float) $limits['vcpus'], 'memoryBytes' => (int) $limits['memoryBytes'], 'diskBytes' => (int) $limits['diskBytes']];
    }

    public static function present(StorageInstance $i): array
    {
        $hostname = $i->server?->storage_hostname;

        return [
            'id' => $i->id,
            'customerId' => $i->customer_id,
            'serverId' => $i->server_id,
            'serverName' => $i->server?->name,
            // The S3 endpoint of the storage server. The S3 clients use path-style addresses:
            // https://<host name>/<bucket>/<key>.
            'endpoint' => $hostname === null ? null : "https://{$hostname}",
            // The port on the private service address of the server. Only root and the edge
            // proxy connect to it.
            'port' => $i->port,
            'status' => $i->status,
            'limits' => $i->limits,
            'createdAt' => $i->created_at?->toIso8601String(),
        ];
    }
}
