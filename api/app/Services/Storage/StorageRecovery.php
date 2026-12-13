<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Server;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\JobDispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G04: the storage instances in the recovery of a lost server (App\Services\ServerRecoveries,
 * docs/storage.md#when-a-storage-server-is-lost). The panel moves the storage instances to a
 * different storage server, and makes them again with the same buckets and the same keys. The
 * buckets have no backups: they come back empty. The S3 endpoint is the host name of the new
 * storage server.
 */
final class StorageRecovery
{
    /**
     * The storage instances that a recovery moves: all storage instances of the server, but not
     * the storage instances that the panel removes (fence).
     *
     * @return Collection<int, StorageInstance>
     */
    public static function instances(Server $server): Collection
    {
        return StorageInstance::with('customer')
            ->withCount(['buckets' => fn ($q) => $q->where('status', '!=', StorageBucket::REMOVING)])
            ->where('server_id', $server->id)->where('status', '!=', StorageInstance::REMOVING)
            ->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return list<array{id: string, customerId: string, customerName: ?string, buckets: int}> */
    public static function plan(Server $server): array
    {
        return self::instances($server)->map(fn (StorageInstance $i) => [
            'id' => $i->id, 'customerId' => $i->customer_id, 'customerName' => $i->customer?->name, 'buckets' => $i->buckets_count,
        ])->values()->all();
    }

    /**
     * The storage servers that can get the storage instances of the server (check): healthy,
     * ready, and with no storage instance of the same customers.
     *
     * @return list<array{id: string, name: string, hostname: string}>
     */
    public static function targets(Server $server): array
    {
        $customers = self::instances($server)->pluck('customer_id')->unique()->values();
        if ($customers->isEmpty()) {
            return [];
        }

        return Server::whereJsonContains('roles', 'storage')->where('id', '!=', $server->id)->where('state', 'healthy')->orderBy('name')->get()
            ->filter(fn (Server $s) => StorageServers::ready($s) && ! StorageInstance::where('server_id', $s->id)->whereIn('customer_id', $customers)->exists())
            ->map(fn (Server $s) => ['id' => $s->id, 'name' => $s->name, 'hostname' => (string) $s->storage_hostname])->values()->all();
    }

    /** @throws ValidationException */
    public static function check(Server $server, ?Server $storageServer): void
    {
        $instances = self::instances($server);
        if ($instances->isEmpty()) {
            return;
        }
        if (! $storageServer || $storageServer->id === $server->id || $storageServer->state !== 'healthy' || ! StorageServers::ready($storageServer)) {
            throw ValidationException::withMessages(['storageServerId' => 'This server has storage instances. Select a different storage server that is healthy and ready.']);
        }
        self::refuseCustomers($instances, $storageServer);
    }

    /**
     * The fence: the panel removes the records of the storage instances and the buckets that it
     * removed when the server stopped. Their data is gone with the server. The caller holds the
     * transaction, and then fails the open jobs of the server: the removals then change
     * nothing, and a job that the websites get here is a job of the server or of a different
     * server.
     *
     * The locks are in the order of StorageInstances::make: the row of the storage server, then
     * the storage instances. A change of a storage instance waits until the move is complete,
     * then goes to the new storage server.
     */
    public static function fence(Server $server, ?Server $storageServer): void
    {
        if ($storageServer) {
            Server::whereKey($storageServer->id)->lockForUpdate()->first();
        }
        foreach (StorageInstance::where('server_id', $server->id)->orderBy('id')->lockForUpdate()->get() as $instance) {
            if ($instance->status === StorageInstance::REMOVING) {
                // The websites on the lost server get their variables in the step "websites".
                StorageWebsites::instanceRemoved($instance, $server->id);
                $instance->delete();
            } else {
                $instance->buckets()->where('status', StorageBucket::REMOVING)->delete();
            }
        }
    }

    /**
     * Moves the storage instances of the lost server to the storage server, each one with a
     * free port. The caller holds the transaction, after the fence.
     *
     * @return list<string> the IDs of the storage instances
     *
     * @throws ValidationException
     */
    public static function move(Server $server, ?Server $storageServer): array
    {
        $instances = self::instances($server);
        if ($instances->isEmpty() || ! $storageServer) {
            return [];
        }
        // The lock on the server row stops a new storage instance on the server with the same
        // port, or of the same customer (StorageInstances::make).
        Server::whereKey($storageServer->id)->lockForUpdate()->first();
        self::refuseCustomers($instances, $storageServer);
        foreach ($instances as $instance) {
            $port = StorageInstances::freePort($storageServer->id);
            if ($port === null) {
                throw ValidationException::withMessages(['storageServerId' => "The server {$storageServer->name} has ".StorageInstance::PORTS.' storage instances. Select a different storage server.']);
            }
            $instance->update(['server_id' => $storageServer->id, 'port' => $port, 'status' => StorageInstance::STARTING]);
            $instance->buckets()->where('status', '!=', StorageBucket::REMOVING)->update(['status' => StorageBucket::CREATING]);
        }

        return $instances->modelKeys();
    }

    /**
     * The parts of the step "storage": each storage instance, then its buckets, then its keys.
     * Each storage instance with buckets gets a note. A storage instance that an administrator
     * removes after the fence is not a part.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $notes
     * @return list<string>
     */
    public static function items(array $ids, array &$notes): array
    {
        $items = [];
        $instances = StorageInstance::with(['customer', 'server'])->whereIn('id', $ids)->where('status', '!=', StorageInstance::REMOVING)->orderBy('created_at')->orderBy('id')->get();
        foreach ($instances as $instance) {
            $buckets = $instance->buckets()->where('status', '!=', StorageBucket::REMOVING)->orderBy('name')->pluck('id')->all();
            $items = [...$items, "storageInstance:{$instance->id}", ...array_map(fn ($id) => "storageBucket:{$id}", $buckets), "storageKeys:{$instance->id}"];
            if ($buckets) {
                $notes[] = "The lost server has no backup of the buckets of {$instance->customer?->name}. The buckets are empty.";
            }
            $notes[] = "The storage instances are on {$instance->server?->name} now. Their S3 endpoint is https://{$instance->server?->storage_hostname}. The websites get the new endpoint. Tell the customers to change the endpoint in their other S3 clients.";
        }

        return $items;
    }

    /**
     * The parts that "Try again" sends in the step "storage": the parts that failed. A storage
     * instance that is "failed" now possibly lost a part of its data, for example after a
     * removal that failed: the panel makes it again, then all its buckets and its keys, as
     * StorageInstanceController::makeAgain does.
     *
     * @param  list<string>  $failed
     * @return list<string>
     */
    public static function retried(array $failed): array
    {
        $items = [];
        foreach ($failed as $item) {
            [$kind, $id] = explode(':', $item, 2) + [1 => ''];
            $instanceId = $kind === 'storageBucket' ? StorageBucket::whereKey($id)->value('storage_instance_id') : $id;
            if (is_string($instanceId) && StorageInstance::whereKey($instanceId)->where('status', StorageInstance::FAILED)->exists()) {
                $notes = [];
                // The part that failed stays in the list, also when it is not a part now (for
                // example a bucket that the panel removes): its job that failed then goes.
                $items = [...$items, ...self::items([$instanceId], $notes), $item];
            } else {
                $items[] = $item;
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * Sends the job of one part. The same jobs make a storage instance again after a failure
     * (StorageInstanceController::makeAgain), with the marks of the recovery. A part that an
     * administrator removes after the fence gets no job: the agent would make it again.
     *
     * @param  array<string, string>  $mark
     */
    public static function send(string $kind, string $id, array $mark): ?AgentJob
    {
        $instanceId = $kind === 'storageBucket' ? StorageBucket::whereKey($id)->value('storage_instance_id') : $id;
        if (! is_string($instanceId) || ! in_array($kind, ['storageBucket', 'storageInstance', 'storageKeys'], true)) {
            return null;
        }

        // The lock on the storage instance: a removal of the storage instance or of a bucket
        // waits, then sees the open job (StorageInstanceController::refuseOpenChange).
        return DB::transaction(function () use ($kind, $id, $instanceId, $mark) {
            $instance = StorageInstance::with(['customer', 'server'])->lockForUpdate()->find($instanceId);
            if (! $instance || $instance->status === StorageInstance::REMOVING) {
                return null;
            }
            if ($kind === 'storageInstance') {
                if ($instance->status === StorageInstance::FAILED) {
                    $instance->update(['status' => StorageInstance::STARTING]);
                }

                return app(JobDispatcher::class)->dispatch($instance->server, AgentAction::SetStorageInstance, ['storageInstance' => $instance->forAgent(), 'create' => true] + $mark,
                    "Recover storage instance of {$instance->customer->name}", ref: StorageOutcome::REF.$instance->id, customerId: $instance->customer_id);
            }
            if ($kind === 'storageBucket') {
                $bucket = $instance->buckets()->with('customer')->lockForUpdate()->find($id);
                if (! $bucket || $bucket->status === StorageBucket::REMOVING) {
                    return null;
                }
                $bucket->update(['status' => StorageBucket::CREATING]);

                return StorageBuckets::dispatch($bucket, $instance, "Recover bucket {$bucket->name}", $mark);
            }

            // Also with no keys of the customer: the job writes the panel key.
            return StorageKeys::writeAgain($instance, null, "Recover the keys of the storage instance of {$instance->customer->name}", $mark);
        });
    }

    /** @throws ValidationException */
    private static function refuseCustomers(Collection $instances, Server $storageServer): void
    {
        $taken = StorageInstance::with('customer')->where('server_id', $storageServer->id)->whereIn('customer_id', $instances->pluck('customer_id'))->orderBy('id')->first();
        if ($taken) {
            throw ValidationException::withMessages(['storageServerId' => "{$taken->customer?->name} has a storage instance on the server {$storageServer->name}. A customer has one storage instance on each storage server. Select a different storage server."]);
        }
    }
}
