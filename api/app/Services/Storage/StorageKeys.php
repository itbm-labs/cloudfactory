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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The S3 keys of the storage instances (docs/storage.md#the-keys).
 *
 * The agent writes all keys of a storage instance to its identity file in one step. The keys
 * are not in the jobs: the panel adds the keys of now each time that it sends a job (forAgent),
 * with the keys version of the storage instance. Each change of a key or of a bucket makes the
 * keys version larger, and the agent does not write keys with a version that is older than the
 * version on the server. Thus the jobs can run in a different order, and the server always
 * gets the newest keys.
 */
class StorageKeys
{
    /** The actions of the jobs that write the keys. */
    private const ACTIONS = [AgentAction::DeleteStorageBucket, AgentAction::SetStorageKeys];

    /**
     * Makes a new key with an access key ID and a secret key. The caller sends the keys to the
     * agent with SetStorageKeys.
     *
     * @param  array<string, string>  $grants  The access level for each bucket ID.
     * @return array{0: StorageKey, 1: string} The key and its secret key.
     *
     * @throws ValidationException
     */
    public static function make(StorageInstance $instance, string $name, array $grants): array
    {
        return DB::transaction(function () use ($instance, $name, $grants) {
            // The new row has a foreign key to the customer, so the database locks the customer
            // row too. The customer goes first, as in each request (Customer::lockForLimits).
            Customer::lockForLimits($instance->customer_id);
            $instance = self::lock($instance);
            StorageBuckets::checkUsable($instance, 'name');
            if ($instance->storageKeys()->count() >= StorageKey::MAX) {
                throw ValidationException::withMessages(['name' => 'A storage instance can have '.StorageKey::MAX.' keys. Remove a key first.']);
            }
            self::checkName($instance, $name);
            $secret = Str::random(40);
            $key = StorageKey::create([
                'customer_id' => $instance->customer_id,
                'storage_instance_id' => $instance->id,
                'name' => $name,
                'access_key' => self::newAccessKey(),
                'secret_key' => $secret,
                'status' => StorageKey::PENDING,
                'version' => self::nextVersion($instance),
            ]);
            $key->buckets()->sync(self::pivot($grants));

            return [$key, $secret];
        });
    }

    /**
     * Gives a key a new name or new grants. New grants change the keys of the storage instance.
     *
     * @param  array<string, string>|null  $grants
     * @return bool True when the agent must write the keys again.
     *
     * @throws ValidationException
     */
    public static function change(StorageKey $key, ?string $name, ?array $grants): bool
    {
        return DB::transaction(function () use ($key, $name, $grants) {
            $instance = self::lock($key->storageInstance);
            $key = StorageKey::lockForUpdate()->findOrFail($key->id);
            if ($key->status === StorageKey::REMOVING) {
                throw ValidationException::withMessages(['name' => 'The panel removes this key.']);
            }
            if ($name !== null && $name !== $key->name) {
                self::checkName($instance, $name);
                $key->update(['name' => $name]);
            }
            // The grants for a bucket that the panel removes are not in the request. The key
            // keeps them until the removal is complete, or gets them back when it fails.
            $removing = $key->buckets()->where('status', StorageBucket::REMOVING)->get()
                ->mapWithKeys(fn (StorageBucket $b) => [$b->id => $b->pivot->access])->all();
            if ($grants === null || array_diff_key(self::grantsOf($key), $removing) == $grants) {
                return false;
            }
            if ($key->website_id !== null) {
                throw ValidationException::withMessages(['grants' => 'This is the key of a website. It can use only the bucket of the website. Turn off the storage of the website first.']);
            }
            StorageBuckets::checkUsable($instance, 'grants');
            $key->buckets()->sync(self::pivot($grants + $removing));
            $key->update(['status' => StorageKey::PENDING, 'version' => self::nextVersion($instance)]);

            return true;
        });
    }

    /**
     * Marks a key for removal. The key operates until the agent wrote the other keys.
     *
     * @throws ValidationException
     */
    public static function remove(StorageKey $key): void
    {
        DB::transaction(function () use ($key) {
            $instance = self::lock($key->storageInstance);
            StorageBuckets::checkUsable($instance, 'storageKey');
            $key = StorageKey::lockForUpdate()->findOrFail($key->id);
            if ($key->website_id !== null) {
                throw ValidationException::withMessages(['storageKey' => 'A website uses this key. Turn off the storage of the website first.']);
            }
            $key->update(['status' => StorageKey::REMOVING, 'version' => self::nextVersion($instance)]);
        });
    }

    /**
     * The grants of a request, checked: each bucket is a bucket of the storage instance that the
     * agent does not remove.
     *
     * @param  list<array{bucketId: string, access: string}>  $grants
     * @return array<string, string> The access level for each bucket ID.
     *
     * @throws ValidationException
     */
    public static function grants(StorageInstance $instance, array $grants): array
    {
        $out = [];
        foreach ($grants as $i => $grant) {
            $bucket = StorageBucket::where(['id' => $grant['bucketId'], 'storage_instance_id' => $instance->id])->first();
            if (! $bucket || $bucket->status === StorageBucket::REMOVING) {
                throw ValidationException::withMessages(["grants.{$i}.bucketId" => 'Select a bucket in the storage instance of the key.']);
            }
            if (isset($out[$bucket->id])) {
                throw ValidationException::withMessages(["grants.{$i}.bucketId" => 'Give each bucket one time only.']);
            }
            $out[$bucket->id] = $grant['access'];
        }
        ksort($out);

        return $out;
    }

    /** The validation rules of the grants of a request. */
    public static function grantRules(bool $required): array
    {
        return [
            'grants' => [$required ? 'present' : 'sometimes', 'array', 'max:100'],
            'grants.*.bucketId' => ['required', 'string'],
            'grants.*.access' => ['required', 'string', 'in:'.implode(',', StorageKey::ACCESS)],
        ];
    }

    /**
     * Makes the keys version of a storage instance larger, for a change of its keys or of its
     * buckets. The caller holds the lock on the storage instance (lock).
     */
    public static function nextVersion(StorageInstance $instance): int
    {
        $instance->update(['keys_version' => $instance->keys_version + 1]);

        return $instance->keys_version;
    }

    /**
     * Gives a key that failed a new version, so that the agent writes the keys again.
     *
     * @throws ValidationException
     */
    public static function retry(StorageKey $key): void
    {
        DB::transaction(function () use ($key) {
            $instance = self::lock($key->storageInstance);
            StorageBuckets::checkUsable($instance, 'storageKey');
            $key = StorageKey::lockForUpdate()->findOrFail($key->id);
            if ($key->status !== StorageKey::FAILED) {
                throw ValidationException::withMessages(['storageKey' => 'Only a key that the panel could not write can be written again.']);
            }
            $key->update(['status' => StorageKey::PENDING, 'version' => self::nextVersion($instance)]);
        });
    }

    /**
     * Writes all keys of a storage instance again, with a new keys version. For example, a
     * removal of a bucket that failed possibly wrote the keys with no grants for the bucket.
     * The keys that the job concerns get the new version, so that a failure of the job marks
     * them "failed": the keys with a grant for $bucket, or all keys with no $bucket.
     *
     * @param  array<string, mixed>  $extra  More values of the payload.
     */
    public static function writeAgain(StorageInstance $instance, ?StorageBucket $bucket, string $title, array $extra = []): AgentJob
    {
        // The job goes to the server of the locked row: the recovery of a lost server possibly
        // moved the storage instance after the caller read it.
        return DB::transaction(function () use ($instance, $bucket, $title, $extra) {
            $locked = self::lock($instance);
            $version = self::nextVersion($locked);
            $locked->storageKeys()->where('status', '!=', StorageKey::REMOVING)
                ->when($bucket, fn ($q) => $q->whereHas('buckets', fn ($b) => $b->whereKey($bucket->id)))
                ->update(['status' => StorageKey::PENDING, 'version' => $version]);

            return self::dispatch($locked, $version, $title, $extra);
        });
    }

    /**
     * Sends a job that writes the keys of the storage instance with the keys version $version.
     *
     * @param  array<string, mixed>  $extra  More values of the payload.
     */
    public static function dispatch(StorageInstance $instance, int $version, string $title, array $extra = []): AgentJob
    {
        return app(JobDispatcher::class)->dispatch($instance->server, AgentAction::SetStorageKeys, [
            'storageInstance' => $instance->forAgent(),
            'keysVersion' => $version,
            ...$extra,
        ], $title, ref: StorageOutcome::REF.$instance->id, customerId: $instance->customer_id);
    }

    /** The storage instance with a lock on its row. Each change of the keys version holds it. */
    public static function lock(StorageInstance $instance): StorageInstance
    {
        return StorageInstance::lockForUpdate()->findOrFail($instance->id);
    }

    /**
     * The keys of the storage instance of a job, for the agent. The keys are not in the job: the
     * panel adds them each time that it sends the job. The panel key is in "panel": it is not
     * one of the keys of the customer.
     */
    public static function forAgent(AgentJob $job): array
    {
        if (! in_array($job->action, self::ACTIONS, true)) {
            return [];
        }
        $instance = StorageInstance::find($job->payload['storageInstance']['id'] ?? null);
        if (! $instance) {
            return [];
        }

        // The version and the keys are from one moment.
        return DB::transaction(function () use ($instance) {
            $instance = self::lock($instance);
            $keys = $instance->storageKeys()->where('status', '!=', StorageKey::REMOVING)
                ->with(['buckets' => fn ($q) => $q->where('status', '!=', StorageBucket::REMOVING)])
                ->orderBy('id')->get();

            return ['storageKeys' => [
                'version' => $instance->keys_version,
                'keys' => $keys->map(fn (StorageKey $k) => [
                    'id' => $k->id,
                    'accessKey' => $k->access_key,
                    'secretKey' => $k->secret_key,
                    'grants' => $k->buckets->sortBy('name')->values()->map(fn (StorageBucket $b) => ['bucket' => $b->name, 'access' => $b->pivot->access])->all(),
                ])->all(),
                'panel' => ['accessKey' => $instance->panel_access_key, 'secretKey' => $instance->panel_secret_key],
            ]];
        });
    }

    /**
     * Records the result of a job that wrote the keys with the keys version $version, or a
     * newer version. The keys with this version or an older version are now on the server:
     * the panel removes the keys that it removes, and the other keys are active. When the job
     * failed, the keys of the job (the keys with this version) failed. A website gets the
     * variables of its key when the key becomes active.
     */
    public static function written(StorageInstance $instance, int $version, bool $succeeded): void
    {
        $keys = $instance->storageKeys()->where('version', $succeeded ? '<=' : '=', $version);
        if (! $succeeded) {
            $keys->where('status', StorageKey::PENDING)->update(['status' => StorageKey::FAILED]);

            return;
        }
        (clone $keys)->where('status', StorageKey::REMOVING)->delete();
        $keys->whereIn('status', [StorageKey::PENDING, StorageKey::FAILED]);
        $websites = (clone $keys)->whereNotNull('website_id')->pluck('website_id')->all();
        $keys->update(['status' => StorageKey::ACTIVE]);
        StorageWebsites::keysActive($websites);
    }

    public static function present(StorageKey $k): array
    {
        $k->loadMissing(['buckets', 'storageInstance.server']);
        $hostname = $k->storageInstance?->server?->storage_hostname;

        return [
            'id' => $k->id,
            'name' => $k->name,
            'customerId' => $k->customer_id,
            'storageInstanceId' => $k->storage_instance_id,
            'endpoint' => $hostname === null ? null : "https://{$hostname}",
            'region' => StorageInstances::REGION,
            'accessKey' => $k->access_key,
            'status' => $k->status,
            // The website that gets the key in its environment variables, or null.
            'websiteId' => $k->website_id,
            'grants' => $k->buckets->sortBy('name')->values()->map(fn (StorageBucket $b) => [
                'bucketId' => $b->id,
                'bucketName' => $b->name,
                'access' => $b->pivot->access,
            ])->all(),
            'createdAt' => $k->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, string> */
    private static function grantsOf(StorageKey $key): array
    {
        $grants = $key->buckets()->get()->mapWithKeys(fn (StorageBucket $b) => [$b->id => $b->pivot->access])->all();
        ksort($grants);

        return $grants;
    }

    /**
     * @param  array<string, string>  $grants
     * @return array<string, array{access: string}>
     */
    private static function pivot(array $grants): array
    {
        return array_map(fn (string $access) => ['access' => $access], $grants);
    }

    /** @throws ValidationException */
    private static function checkName(StorageInstance $instance, string $name): void
    {
        if ($instance->storageKeys()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'A key with this name exists in this storage instance.']);
        }
    }

    /** A new access key ID: "CF" and 18 capital letters and digits. */
    private static function newAccessKey(): string
    {
        do {
            $id = 'CF'.strtoupper(Str::random(18));
        } while (StorageKey::where('access_key', $id)->exists());

        return $id;
    }
}
