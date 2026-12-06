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
     * The CPU and memory limits of a new storage instance when the administrator sets none: 1
     * vCPU and 512 MB of memory. The disk limit is the free S3 storage of the plan of the
     * customer (StorageLimits::freeDisk). SeaweedFS 4.55 with one volume server uses
     * approximately 150 MB of memory with no load (not measured on a real server).
     */
    public const DEFAULT_LIMITS = ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2];

    /**
     * The region of the S3 endpoints. SeaweedFS does not check the region of a signature, but
     * the S3 libraries need one (not tested on a real server).
     */
    public const REGION = 'us-east-1';

    /**
     * Makes the record of a new storage instance. The caller sends it to the agent with
     * SetStorageInstance. With no limits, the storage instance gets the default limits and the
     * free S3 storage of the plan of the customer. $field is the field of the errors about the
     * customer and its plan.
     *
     * @param  array{vcpus: float|int, memoryBytes: int, diskBytes: int}|null  $limits
     *
     * @throws ValidationException
     */
    public static function make(Customer $customer, Server $server, ?array $limits = null, string $field = 'customerId'): StorageInstance
    {
        StorageServers::checkReady($server, 'serverId');

        return DB::transaction(function () use ($customer, $server, $limits, $field) {
            // The lock on the customer row stops two requests from passing the S3 storage of
            // the plan at the same time. The lock on the server row stops two requests from
            // getting the same port. The unique index stops a second instance of the customer.
            // The locks are in this order in each request.
            $customer = Customer::lockForLimits($customer->id);
            Server::whereKey($server->id)->lockForUpdate()->first();
            if (StorageInstance::where(['customer_id' => $customer->id, 'server_id' => $server->id])->exists()) {
                throw ValidationException::withMessages([$field => "{$customer->name} has a storage instance on the server {$server->name}. A customer has one storage instance on each storage server."]);
            }
            if ($limits === null) {
                $limits = [...self::DEFAULT_LIMITS, 'diskBytes' => StorageLimits::freeDisk($customer, $field)];
            } else {
                StorageLimits::checkDisk($customer, (int) $limits['diskBytes']);
            }
            $port = self::freePort($server->id);
            if ($port === null) {
                throw ValidationException::withMessages(['serverId' => "The server {$server->name} has ".StorageInstance::PORTS.' storage instances. Select a different storage server.']);
            }

            return StorageInstance::create([
                'customer_id' => $customer->id,
                'server_id' => $server->id,
                'port' => $port,
                'limits' => $limits,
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
    public static function host(Customer $customer, string $field = 'serverId'): Server
    {
        $servers = Server::whereJsonContains('roles', 'storage')->where('storage_status', 'running')->orderBy('name')->get()
            ->filter(fn (Server $s) => StorageServers::ready($s))
            ->reject(fn (Server $s) => StorageInstance::where(['customer_id' => $customer->id, 'server_id' => $s->id])->exists());
        if ($servers->isEmpty()) {
            throw ValidationException::withMessages([$field => 'No storage server can get a storage instance for this customer. Ask your provider to set up storage on a server.']);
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
            'region' => self::REGION,
            'status' => $i->status,
            'limits' => $i->limits,
            'createdAt' => $i->created_at?->toIso8601String(),
        ];
    }
}
