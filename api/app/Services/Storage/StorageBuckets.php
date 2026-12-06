<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Services\JobDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules for the S3 buckets (docs/storage.md#buckets): the plan limit, the storage instance
 * of a new bucket, and the answers of the API.
 */
class StorageBuckets
{
    /**
     * Makes the record of a new bucket. With no storage instance, the bucket goes in the
     * storage instance of the customer. A customer with no storage instance gets one on the
     * storage server that the panel selects, with the S3 storage of its plan. $created is true
     * when the panel made the storage instance: the caller then sends it to the agent too.
     *
     * @return array{0: StorageBucket, 1: bool}
     *
     * @throws ValidationException
     */
    public static function make(Customer $customer, string $name, ?StorageInstance $instance = null): array
    {
        return DB::transaction(function () use ($customer, $name, $instance) {
            // The count and the new row are in one transaction, with a lock on the customer
            // row and the rows of its resellers. Two requests then cannot pass the limit at the
            // same time.
            $customer = Customer::lockForLimits($customer->id);
            StorageLimits::checkBuckets($customer);
            if (StorageBucket::where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => 'A bucket with this name exists. The names of the buckets are unique on all storage servers. Use a different name, for example with the name of your company.']);
            }
            $created = false;
            $instance ??= self::instanceOf($customer->id);
            if ($instance === null) {
                $instance = StorageInstances::make($customer, StorageInstances::host($customer, 'name'), null, 'name');
                $created = true;
            }
            // The lock on the storage instance stops a removal of the storage instance at the
            // same time (StorageInstanceController::destroy).
            $instance = StorageKeys::lock($instance);
            self::checkUsable($instance, 'name');

            $bucket = StorageBucket::create([
                'customer_id' => $customer->id,
                'storage_instance_id' => $instance->id,
                'name' => $name,
                'status' => StorageBucket::CREATING,
            ]);

            return [$bucket, $created];
        });
    }

    /**
     * The storage instance of a customer for a new bucket or key: the oldest storage instance
     * that operates, or else the oldest storage instance.
     */
    public static function instanceOf(string $customerId): ?StorageInstance
    {
        $instances = StorageInstance::where('customer_id', $customerId)->orderBy('created_at')->orderBy('id');

        return (clone $instances)->whereIn('status', [StorageInstance::STARTING, StorageInstance::RUNNING])->first() ?? $instances->first();
    }

    /**
     * Makes the buckets and the keys of a storage instance again, after the administrator made
     * the storage instance again. A removal of the storage instance that failed possibly
     * removed its data. For buckets and keys that exist, the jobs make no change. The caller
     * holds the lock on the storage instance.
     */
    public static function makeAgain(StorageInstance $instance): void
    {
        $customer = $instance->customer;
        foreach ($instance->buckets()->where('status', '!=', StorageBucket::REMOVING)->orderBy('name')->get() as $bucket) {
            $bucket->update(['status' => StorageBucket::CREATING]);
            self::dispatch($bucket, $instance, "Create bucket {$bucket->name}");
        }
        if ($instance->storageKeys()->where('status', '!=', StorageKey::REMOVING)->exists()) {
            StorageKeys::writeAgain($instance, null, "Write the keys of the storage instance of {$customer->name} again");
        }
    }

    /** Sends the job that makes a bucket. */
    public static function dispatch(StorageBucket $bucket, StorageInstance $instance, string $title): AgentJob
    {
        return app(JobDispatcher::class)->dispatch($instance->server, AgentAction::SetStorageBucket, [
            'storageInstance' => $instance->forAgent(),
            'bucket' => $bucket->name,
            'storageBucket' => $bucket->id,
        ], $title, ref: StorageOutcome::REF.$instance->id, customerId: $bucket->customer_id);
    }

    /**
     * Refuses a change in a storage instance that the agent removes or could not make.
     *
     * @throws ValidationException
     */
    public static function checkUsable(StorageInstance $instance, string $field): void
    {
        if ($instance->status === StorageInstance::REMOVING) {
            throw ValidationException::withMessages([$field => 'The panel removes this storage instance.']);
        }
        if ($instance->status === StorageInstance::FAILED) {
            throw ValidationException::withMessages([$field => 'The panel could not make the storage instance of this customer. Ask your provider to make it again.']);
        }
    }

    public static function present(StorageBucket $b): array
    {
        $hostname = $b->storageInstance?->server?->storage_hostname;

        return [
            'id' => $b->id,
            'name' => $b->name,
            'customerId' => $b->customer_id,
            'storageInstanceId' => $b->storage_instance_id,
            'serverName' => $b->storageInstance?->server?->name,
            // The path-style address of the bucket.
            'url' => $hostname === null ? null : "https://{$hostname}/{$b->name}",
            'status' => $b->status,
            'createdAt' => $b->created_at?->toIso8601String(),
        ];
    }
}
