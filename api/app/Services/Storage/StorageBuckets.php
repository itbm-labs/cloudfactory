<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\Branding;
use App\Services\JobDispatcher;
use App\Services\PanelCertificate;
use App\Validation\Input;
use App\Validation\InputRules;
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
     * Use create() to make the bucket and to send its jobs.
     *
     * @param  array<string, mixed>  $attributes  More values of the bucket, for example "cors_origins".
     * @return array{0: StorageBucket, 1: bool}
     *
     * @throws ValidationException
     */
    public static function make(Customer $customer, string $name, ?StorageInstance $instance = null, array $attributes = []): array
    {
        return DB::transaction(function () use ($customer, $name, $instance, $attributes) {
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
                'cors_origins' => [],
                ...$attributes,
                'customer_id' => $customer->id,
                'storage_instance_id' => $instance->id,
                'name' => $name,
                'status' => StorageBucket::CREATING,
            ]);

            return [$bucket, $created];
        });
    }

    /**
     * Makes a bucket (make) and sends its jobs. When the panel made a storage instance for the
     * bucket, the job of the storage instance goes first. A job that writes the keys of the
     * storage instance comes after the job of the bucket: a new storage instance has no keys,
     * and the job gives it the panel key.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{bucket: StorageBucket, instance: StorageInstance, created: bool, job: AgentJob, instanceJob: ?AgentJob, keysJob: ?AgentJob}
     *
     * @throws ValidationException
     */
    public static function create(Customer $customer, string $name, ?StorageInstance $instance = null, array $attributes = []): array
    {
        // The jobs are in the transaction of the new records. A removal of the storage instance
        // then cannot come between the two.
        return DB::transaction(function () use ($customer, $name, $instance, $attributes) {
            [$bucket, $created] = self::make($customer, $name, $instance, $attributes);
            $instance = $bucket->storageInstance()->with('server')->firstOrFail();
            $bucket->setRelation('storageInstance', $instance)->setRelation('customer', $customer);
            // The agent of the server makes the storage instance first. The job of the bucket
            // also makes it when it runs first.
            $instanceJob = $created ? app(JobDispatcher::class)->dispatch($instance->server, AgentAction::SetStorageInstance, ['storageInstance' => $instance->forAgent(), 'create' => true],
                "Create storage instance of {$customer->name}", ref: StorageOutcome::REF.$instance->id, customerId: $customer->id) : null;
            $job = self::dispatch($bucket, $instance, "Create bucket {$bucket->name}");
            $keysJob = $created ? StorageKeys::writeAgain($instance, null, "Write the keys of the storage instance of {$customer->name}") : null;

            return ['bucket' => $bucket, 'instance' => $instance, 'created' => $created, 'job' => $job, 'instanceJob' => $instanceJob, 'keysJob' => $keysJob];
        });
    }

    /**
     * Gives a ready bucket new CORS origins. The job sets them in SeaweedFS. When the job fails,
     * the bucket gets its old origins again (StorageOutcome).
     *
     * @param  list<string>  $origins
     * @return AgentJob|null Null when the origins did not change.
     *
     * @throws ValidationException
     */
    public static function changeCors(StorageBucket $bucket, array $origins): ?AgentJob
    {
        return DB::transaction(function () use ($bucket, $origins) {
            // The locks are in the order of the other requests: the storage instance, then the bucket.
            $instance = StorageKeys::lock($bucket->storageInstance);
            $locked = StorageBucket::lockForUpdate()->findOrFail($bucket->id)->setRelations($bucket->getRelations());
            $previous = $locked->cors_origins ?? [];
            if ($previous === $origins) {
                return null;
            }
            if ($locked->status !== StorageBucket::READY) {
                throw ValidationException::withMessages(['corsOrigins' => 'Only a bucket with the status "ready" can get new CORS origins.']);
            }
            self::checkUsable($instance, 'corsOrigins');
            // One change at a time: the panel goes back to the old origins when the job fails.
            self::refuseOpenJob($instance, 'corsOrigins');
            self::checkOrigins($locked->customer, $origins);
            $locked->update(['cors_origins' => $origins]);

            return self::dispatch($locked, $instance, "Change bucket {$locked->name}", ['previousCorsOrigins' => $previous]);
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
            self::dispatch($bucket->setRelation('customer', $customer), $instance, "Create bucket {$bucket->name}");
        }
        // Also with no keys of the customer: the job writes the panel key.
        StorageKeys::writeAgain($instance, null, "Write the keys of the storage instance of {$customer->name} again");
    }

    /**
     * Sends the job that makes a bucket or changes it. The job has the CORS origins of the
     * bucket (originsFor).
     *
     * @param  array<string, mixed>  $extra  More values of the payload.
     */
    public static function dispatch(StorageBucket $bucket, StorageInstance $instance, string $title, array $extra = []): AgentJob
    {
        return app(JobDispatcher::class)->dispatch($instance->server, AgentAction::SetStorageBucket, [
            'storageInstance' => $instance->forAgent(),
            'bucket' => $bucket->name,
            'storageBucket' => $bucket->id,
            'corsOrigins' => self::originsFor($bucket),
            ...$extra,
        ], $title, ref: StorageOutcome::REF.$instance->id, customerId: $bucket->customer_id);
    }

    /**
     * The origins of the web panel that the users of the bucket use: the panel domain, the panel
     * domain of the brand of the customer, and the panel domain of each reseller above it. A
     * reseller further up sees the buckets of all customers below it in its own brand
     * (docs/resellers.md). The bucket browser of the panel uploads from these origins, so each
     * bucket permits them (CORS). The panel does not keep them in the bucket.
     *
     * @return list<string>
     */
    public static function panelOrigins(?Customer $customer): array
    {
        $origins = ['https://'.strtolower(PanelCertificate::domain()), strtolower(Branding::panelUrl($customer))];
        foreach ($customer?->ancestors() ?? [] as $reseller) {
            $origins[] = strtolower(Branding::panelUrl($reseller));
        }
        $origins = array_unique($origins);

        return array_values(array_filter($origins, fn (string $o) => Input::valid('storageCorsOrigin', $o)));
    }

    /**
     * The CORS origins of a bucket for the agent: the origins of the panel first, then the
     * origins of the bucket, each one time. The API refuses more origins than the agent
     * permits (checkOrigins). When a reseller gets a panel domain later, the origins at the
     * end do not go to the agent.
     *
     * @return list<string>
     */
    public static function originsFor(StorageBucket $bucket): array
    {
        $bucket->loadMissing('customer');
        $origins = array_values(array_unique([...self::panelOrigins($bucket->customer), ...($bucket->cors_origins ?? [])]));

        return array_slice($origins, 0, InputRules::MAX_STORAGE_CORS_ORIGINS);
    }

    /** The validation rules of the CORS origins of a request. */
    public static function corsRules(bool $required): array
    {
        return [
            'corsOrigins' => [$required ? 'present' : 'sometimes', 'array', 'max:'.InputRules::MAX_STORAGE_CORS_ORIGINS],
            'corsOrigins.*' => ['required', 'string', 'distinct', Input::rule('storageCorsOrigin')],
        ];
    }

    /**
     * Refuses CORS origins that, with the origins of the panel, are more than the agent permits.
     *
     * @param  list<string>  $origins
     *
     * @throws ValidationException
     */
    public static function checkOrigins(?Customer $customer, array $origins, string $field = 'corsOrigins'): void
    {
        $panel = self::panelOrigins($customer);
        if (count(array_unique([...$panel, ...$origins])) > InputRules::MAX_STORAGE_CORS_ORIGINS) {
            $own = InputRules::MAX_STORAGE_CORS_ORIGINS - count($panel);
            throw ValidationException::withMessages([$field => "A bucket can have {$own} CORS origins. The bucket browser of the panel uses ".count($panel).' more.']);
        }
    }

    /**
     * Refuses a change while a job of the storage instance is not complete.
     *
     * @throws ValidationException
     */
    public static function refuseOpenJob(StorageInstance $instance, string $field): void
    {
        $open = AgentJob::where('ref', StorageOutcome::REF.$instance->id)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages([$field => 'A change of this storage instance is in progress. Wait until it is complete.']);
        }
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
            // The origins that can send requests to the bucket from a browser. The origins of
            // the panel are not in the list.
            'corsOrigins' => array_values($b->cors_origins ?? []),
            // The website that uses the bucket, or null.
            'websiteId' => $b->website_id,
            'createdAt' => $b->created_at?->toIso8601String(),
        ];
    }
}
