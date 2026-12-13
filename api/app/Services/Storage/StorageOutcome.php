<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\JobDispatcher;

/**
 * The result of a storage job for the records of the panel (JobOutcome). The caller holds the
 * transaction of the job.
 */
class StorageOutcome
{
    /** The prefix of the reference of the jobs of a storage instance. */
    public const REF = 'storage-instance:';

    /** @param  array<string, mixed>  $result */
    public static function jobFinished(AgentJob $job, bool $succeeded, array $result = []): void
    {
        $p = $job->payload ?? [];
        match ($job->action) {
            AgentAction::DeleteStorageBucket => self::bucketRemoved($job, $succeeded, $p, $result),
            AgentAction::DeleteStorageInstance => self::instanceRemoved($job, $succeeded, $p),
            AgentAction::SetStorageBucket => self::bucketSet($job, $succeeded, $p),
            AgentAction::SetStorageInstance => self::instanceSet($job, $succeeded, $p),
            AgentAction::SetStorageKeys => self::keysSet($job, $succeeded, $p, $result),
            AgentAction::SetStorageServer => self::serverFinished($job, $succeeded),
            default => null,
        };
    }

    /**
     * Storage operates with the host name of the job. A job that fails keeps the name with the
     * status "failed", and the administrator saves a name again. The panel does not go back to
     * the old name: only a server with no storage instances gets a new name, and while the job
     * runs, a different server can get the old name.
     */
    private static function serverFinished(AgentJob $job, bool $succeeded): void
    {
        $job->server->update(['storage_status' => $succeeded ? 'running' : 'failed']);
    }

    /** @param  array<string, mixed>  $p */
    private static function instanceSet(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status === StorageInstance::REMOVING) {
            return;
        }
        if ($succeeded) {
            $instance->update(['status' => StorageInstance::RUNNING]);

            return;
        }
        // A new storage instance is possibly not on the server. A change of the limits that
        // failed keeps the old limits: for example, the agent does not make a disk smaller
        // than the data on it.
        if ($p['create'] ?? false) {
            $instance->update(['status' => StorageInstance::FAILED]);
        } elseif (is_array($p['previous']['limits'] ?? null)) {
            $instance->update(['limits' => $p['previous']['limits']]);
        }
    }

    /**
     * A storage instance that the agent removed. A removal that fails in its first step
     * ("Stop SeaweedFS") gives the storage instance its status again. After the stop, the
     * storage instance does not operate: a removal that fails in "Remove data" makes it
     * "failed", and the administrator removes it again or makes it again. In the last step, the
     * data is gone, and the panel removes the record.
     *
     * @param  array<string, mixed>  $p
     */
    private static function instanceRemoved(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status !== StorageInstance::REMOVING) {
            return;
        }
        $step = (int) $job->step;
        if ($succeeded || $step >= 2) {
            StorageWebsites::instanceRemoved($instance);
            $instance->delete();

            return;
        }
        // A storage instance that the recovery of a lost server moved is "starting" with no job
        // until the step "storage" (StorageRecovery). After a removal that failed, it is
        // "failed": "Try again" makes it, with its buckets and its keys.
        $previous = is_string($p['previousStatus'] ?? null) && $p['previousStatus'] !== StorageInstance::STARTING ? $p['previousStatus'] : StorageInstance::FAILED;
        $instance->update(['status' => $step === 0 ? $previous : StorageInstance::FAILED]);
    }

    /** @param  array<string, mixed>  $p */
    private static function bucketSet(AgentJob $job, bool $succeeded, array $p): void
    {
        if ($succeeded) {
            self::startAgain($job);
        }
        $bucket = self::bucketOf($job, $p);
        if (! $bucket || $bucket->status === StorageBucket::REMOVING) {
            return;
        }
        // A change of the CORS origins that failed: the bucket stays ready. It gets its old
        // origins again when the job failed before the end of "Configure bucket" (step 2). A
        // failure in "Configure edge proxy" (step 3) comes after SeaweedFS got the new origins.
        if (is_array($p['previousCorsOrigins'] ?? null)) {
            if (! $succeeded && (int) $job->step <= 2) {
                $bucket->update(['cors_origins' => array_values($p['previousCorsOrigins'])]);
            }

            return;
        }
        $bucket->update(['status' => $succeeded ? StorageBucket::READY : StorageBucket::FAILED]);
    }

    /**
     * A bucket that the agent removed: the panel removes the record and the grants of the keys
     * for it. The job also wrote the keys with no grants for the bucket.
     *
     * A removal that fails in its first step ("Write keys") gives the bucket its status again.
     * After that step, SeaweedFS possibly removed the bucket, and the bucket becomes "failed":
     * the user removes it again or makes it again. The job possibly wrote the keys with no
     * grants for the bucket, so the panel writes the keys again with a new version.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $result
     */
    private static function bucketRemoved(AgentJob $job, bool $succeeded, array $p, array $result): void
    {
        $instance = self::instanceOf($job);
        if (! $instance) {
            return;
        }
        // The locks are in the order of the requests: the storage instance, then the bucket.
        $instance = StorageKeys::lock($instance);
        if ($succeeded && is_int($p['keysVersion'] ?? null)) {
            StorageKeys::written($instance, self::writtenVersion($instance, $p['keysVersion'], $result), true);
        }
        $bucket = is_string($p['storageBucket'] ?? null) ? $instance->buckets()->lockForUpdate()->find($p['storageBucket']) : null;
        if (! $bucket || $bucket->status !== StorageBucket::REMOVING) {
            return;
        }
        if ($succeeded) {
            $bucket->delete();

            return;
        }
        $previous = is_string($p['previousStatus'] ?? null) ? $p['previousStatus'] : StorageBucket::FAILED;
        $bucket->update(['status' => (int) $job->step === 0 && $previous !== StorageBucket::CREATING ? $previous : StorageBucket::FAILED]);
        // A storage instance that the panel removes does not operate. While a job of a bucket
        // runs, a storage instance can only fail in the job that makes it: the panel refuses a
        // removal while a job runs. The job of the keys then also starts it (startAgain).
        if ($instance->status !== StorageInstance::REMOVING) {
            StorageKeys::writeAgain($instance, $bucket, "Give the keys the grants of bucket {$bucket->name} again");
        }
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $result
     */
    private static function keysSet(AgentJob $job, bool $succeeded, array $p, array $result): void
    {
        if ($succeeded) {
            self::startAgain($job);
        }
        $instance = self::instanceOf($job);
        if ($instance && is_int($p['keysVersion'] ?? null)) {
            StorageKeys::written($instance, $succeeded ? self::writtenVersion($instance, $p['keysVersion'], $result) : $p['keysVersion'], $succeeded);
        }
    }

    /**
     * The keys version that a job that succeeded wrote. The panel adds the keys when it sends
     * the job, so the agent can get newer keys than the version of the job. The agent reports
     * the keys version of the server. This version is never newer than the version of the
     * panel.
     *
     * @param  array<string, mixed>  $result
     */
    private static function writtenVersion(StorageInstance $instance, int $version, array $result): int
    {
        $server = is_int($result['keysVersion'] ?? null) ? min($result['keysVersion'], (int) $instance->keys_version) : 0;

        return max($version, $server);
    }

    /**
     * A job of a bucket or of the keys that succeeded started the storage instance. When the
     * job that makes the storage instance failed before it, the storage instance still has the
     * status "failed". The panel then sends that job again: only its result shows that
     * SeaweedFS operates with the limits of the panel. A bucket or a key job cannot run after
     * a removal that failed, because the panel refuses them for a storage instance that failed.
     */
    private static function startAgain(AgentJob $job): void
    {
        $instance = self::instanceOf($job);
        if (! $instance) {
            return;
        }
        $instance = StorageKeys::lock($instance);
        if ($instance->status !== StorageInstance::FAILED) {
            return;
        }
        $instance->update(['status' => StorageInstance::STARTING]);
        app(JobDispatcher::class)->dispatch($job->server, AgentAction::SetStorageInstance, ['storageInstance' => $instance->forAgent(), 'create' => true],
            "Create storage instance of {$instance->customer->name}", ref: self::REF.$instance->id, customerId: $instance->customer_id);
    }

    /** @param  array<string, mixed>  $p */
    private static function bucketOf(AgentJob $job, array $p): ?StorageBucket
    {
        $instance = self::instanceOf($job);

        return $instance && is_string($p['storageBucket'] ?? null) ? $instance->buckets()->find($p['storageBucket']) : null;
    }

    private static function instanceOf(AgentJob $job): ?StorageInstance
    {
        $id = str_starts_with((string) $job->ref, self::REF) ? substr((string) $job->ref, strlen(self::REF)) : '';

        return $id === '' ? null : StorageInstance::where('server_id', $job->server_id)->find($id);
    }
}
