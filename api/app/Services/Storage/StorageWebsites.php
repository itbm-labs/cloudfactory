<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Models\Website;
use App\Services\JobDispatcher;
use App\Services\Previews;
use App\Services\Projects\Variables;
use App\Services\WebsiteRemoval;
use App\Services\WebsiteTransfer;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The storage of a website (docs/storage.md#website-storage): one bucket and one key with a
 * write grant for it. The website gets the key in its environment variables.
 *
 * The panel adds the variables when it sends a job with the website (AgentClient), and only
 * while the key is active. They are not in websites.environment, in the jobs, in the exports,
 * in the previews or in the staging copies. When the agent wrote the key, the panel sends
 * SetRuntime, and the website starts again with the variables.
 */
class StorageWebsites
{
    /**
     * The names of the variables. The AWS names make the S3 libraries operate with no change,
     * and the Laravel names make the default "s3" disk of Laravel operate.
     */
    public const VARIABLES = [
        'AWS_ACCESS_KEY_ID',
        'AWS_BUCKET',
        'AWS_DEFAULT_REGION',
        'AWS_ENDPOINT',
        'AWS_ENDPOINT_URL_S3',
        'AWS_REGION',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_USE_PATH_STYLE_ENDPOINT',
        'S3_BUCKET',
    ];

    public static function bucketOf(Website $website): ?StorageBucket
    {
        return StorageBucket::with(['customer', 'storageInstance.server'])->where('website_id', $website->id)->first();
    }

    public static function keyOf(Website $website): ?StorageKey
    {
        return StorageKey::with(['buckets', 'storageInstance.server'])->where('website_id', $website->id)->first();
    }

    /**
     * The names of the storage variables of the website: none while its storage is off.
     *
     * @return list<string>
     */
    public static function namesFor(Website $website): array
    {
        return self::on($website) ? self::VARIABLES : [];
    }

    /** True when the website has a bucket or a key. */
    public static function on(Website $website): bool
    {
        return StorageBucket::where('website_id', $website->id)->exists() || StorageKey::where('website_id', $website->id)->exists();
    }

    /**
     * The variables of the storage of a website, for the agent. Empty when the key of the
     * website is not active: SeaweedFS does not know a key that the agent did not write.
     *
     * @return array<string, string>
     */
    public static function variablesFor(?Website $website): array
    {
        if ($website === null) {
            return [];
        }
        $key = StorageKey::with('storageInstance.server')->where(['website_id' => $website->id, 'status' => StorageKey::ACTIVE])->first();
        $bucket = $key ? StorageBucket::where('website_id', $website->id)->first() : null;
        $host = $key?->storageInstance?->server?->storage_hostname;
        if (! $key || ! $bucket || $host === null) {
            return [];
        }
        $endpoint = "https://{$host}";

        return [
            'AWS_ACCESS_KEY_ID' => $key->access_key,
            'AWS_BUCKET' => $bucket->name,
            'AWS_DEFAULT_REGION' => StorageInstances::REGION,
            'AWS_ENDPOINT' => $endpoint,
            'AWS_ENDPOINT_URL_S3' => $endpoint,
            'AWS_REGION' => StorageInstances::REGION,
            'AWS_SECRET_ACCESS_KEY' => (string) $key->secret_key,
            // The S3 endpoint has path-style addresses only.
            'AWS_USE_PATH_STYLE_ENDPOINT' => 'true',
            'S3_BUCKET' => $bucket->name,
        ];
    }

    /**
     * Refuses the names of the storage variables for the variables of a website while its
     * storage is on: the values (RuntimeController::environment) and the references to a
     * secret manager (SecretRefController), in the field $field.
     *
     * @param  array<string, mixed>  $variables  The new variables of the user, by name.
     *
     * @throws ValidationException
     */
    public static function checkVariables(Website $website, array $variables, string $field = 'variables'): void
    {
        if (self::on($website)) {
            self::checkUserVariables($variables, $field);
        }
    }

    /**
     * The storage of a website for the API.
     *
     * @return array{bucket: array<string, mixed>|null, key: array<string, mixed>|null, endpoint: string|null, region: string, variables: list<string>}
     */
    public static function present(Website $website): array
    {
        $bucket = self::bucketOf($website);
        $key = self::keyOf($website);
        $host = ($bucket ?? $key)?->storageInstance?->server?->storage_hostname;

        return [
            'bucket' => $bucket ? StorageBuckets::present($bucket) : null,
            'key' => $key ? StorageKeys::present($key) : null,
            'endpoint' => $host === null ? null : "https://{$host}",
            'region' => StorageInstances::REGION,
            // The names of the variables that the website gets. The API never gives the values.
            'variables' => $bucket || $key ? self::VARIABLES : [],
        ];
    }

    /**
     * Turns on the storage of a website: a bucket of the customer that no website uses, or a
     * new bucket with the name $name or a name from the website, and a new key with a write
     * grant for the bucket. The plan limits, the locks and the jobs are the same as for a
     * bucket and a key of the Storage page.
     *
     * @return array{bucket: StorageBucket, key: StorageKey, created: bool, jobs: list<AgentJob>}
     *
     * @throws ValidationException
     */
    public static function turnOn(Website $website, ?string $bucketId, ?string $name): array
    {
        if (self::isStatic($website)) {
            throw ValidationException::withMessages(['website' => 'A static website gets no environment variables, so it cannot use storage.']);
        }

        return DB::transaction(function () use ($website, $bucketId, $name) {
            // The lock on the customer stops a second request for the same website: each change
            // of a bucket or a key locks the customer first. A website that went to a different
            // customer while the request waited gets no bucket of the old customer.
            $customer = WebsiteTransfer::lockCustomerOf($website);
            if (self::on($website)) {
                throw ValidationException::withMessages(['website' => 'The storage of this website is on.']);
            }
            if (WebsiteRemoval::running($website)) {
                throw ValidationException::withMessages(['website' => 'The panel removes this website, so it cannot get storage.']);
            }
            // The values and the references to a secret manager of the website. A preview can
            // get them from its website, and the user cannot change them there: the storage
            // variables replace them, as they replace the variables of the project.
            if (! Previews::copiesVariables($website)) {
                self::checkUserVariables(Variables::of($website), 'website');
            }
            self::checkCount($website);
            $jobs = [];
            $created = $bucketId === null;
            if ($bucketId !== null) {
                [$bucket, $instance] = self::freeBucket($website, $bucketId);
                $bucket->update(['website_id' => $website->id]);
            } else {
                $made = StorageBuckets::create($customer, $name ?? self::bucketName($website), null, ['website_id' => $website->id]);
                [$bucket, $instance] = [$made['bucket'], $made['instance']];
                $jobs = array_values(array_filter([$made['instanceJob'], $made['job'], $made['keysJob']]));
            }
            [$key] = StorageKeys::make($instance, self::keyName($instance, $website), [$bucket->id => 'write']);
            $key->update(['website_id' => $website->id]);
            $jobs[] = StorageKeys::dispatch($instance, $key->version, "Create key {$key->name}");

            return ['bucket' => $bucket, 'key' => $key, 'created' => $created, 'jobs' => $jobs];
        });
    }

    /**
     * Turns off the storage of a website: the key goes, and the bucket stays as a bucket of the
     * customer, with its objects. The caller sends SetRuntime, so that the website loses the
     * variables.
     *
     * @return list<AgentJob>
     *
     * @throws ValidationException
     */
    public static function turnOff(Website $website): array
    {
        if (! self::on($website)) {
            throw ValidationException::withMessages(['website' => 'The storage of this website is off.']);
        }

        return self::unlink($website);
    }

    /**
     * The website goes, also a preview: its key goes, and its bucket stays. The panel calls it
     * at the start of the removal (WebsiteRemoval::start) and again when the agent removed the
     * website (JobOutcome), for a key that the website got while the removal ran.
     */
    public static function websiteRemoved(Website $website): void
    {
        if (self::on($website)) {
            self::unlink($website);
        }
    }

    /** Sends SetRuntime to a website, so that it gets its variables of now. */
    public static function applyVariables(Website $website, string $title): AgentJob
    {
        return app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), $title, $website);
    }

    /**
     * The agent wrote the keys of these websites: they are active now (StorageKeys::written).
     * The websites get the variables with SetRuntime. A website that the panel could not make,
     * that moves, or of a suspended customer, gets them with its next job.
     *
     * @param  list<string>  $websiteIds
     */
    public static function keysActive(array $websiteIds): void
    {
        self::applyAll($websiteIds, 'Apply storage variables');
    }

    /**
     * The panel removes a storage instance, and its keys go with it. The websites that used
     * them lose the variables with SetRuntime, except the websites on the server $except. The
     * caller holds the transaction: the panel sends the jobs after the commit, when the keys
     * are gone.
     */
    public static function instanceRemoved(StorageInstance $instance, ?string $except = null): void
    {
        $websiteIds = $instance->storageKeys()->whereNotNull('website_id')
            ->when($except !== null, fn ($q) => $q->whereHas('website', fn ($w) => $w->where('server_id', '!=', $except)))
            ->pluck('website_id')->all();
        self::applyAll($websiteIds, 'Remove storage variables');
    }

    /** @param  list<string>  $websiteIds */
    private static function applyAll(array $websiteIds, string $title): void
    {
        if ($websiteIds === []) {
            return;
        }
        foreach (Website::with(['customer', 'image', 'domains', 'server'])->whereIn('id', array_unique($websiteIds))->orderBy('id')->get() as $website) {
            if (in_array($website->status, [WebsiteStatus::Failed, WebsiteStatus::Moving], true) || ($website->customer?->isSuspended() ?? false)) {
                continue;
            }
            self::applyVariables($website, $title);
        }
    }

    /**
     * A static website has no container with environment variables.
     */
    public static function isStatic(Website $website): bool
    {
        return in_array($website->image?->family, ['edge', 'static'], true);
    }

    /**
     * A free name for the bucket of a website: the host name of the website with "-" in place
     * of the dots, and "-" and 4 random lower-case letters and digits.
     */
    public static function bucketName(Website $website): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($website->name)), '-');
        $base = rtrim(substr($base, 0, 58), '-');
        if ($base === '' || ! Input::valid('storageBucket', "{$base}-0000")) {
            $base = 'website';
        }
        for ($i = 0; $i < 20; $i++) {
            $name = $base.'-'.strtolower(Str::random(4));
            if (Input::valid('storageBucket', $name) && ! StorageBucket::where('name', $name)->exists()) {
                return $name;
            }
        }

        throw ValidationException::withMessages(['name' => 'The panel could not find a free name for the bucket. Give a name.']);
    }

    /**
     * Removes the key of the website and unlinks the bucket. In a storage instance that does
     * not operate, the key stays as a key of the customer: the user removes it on the Storage
     * page later.
     *
     * @return list<AgentJob>
     */
    private static function unlink(Website $website): array
    {
        return DB::transaction(function () use ($website) {
            // The locks are in the order of the other changes: the customer, the storage
            // instance, then the bucket and the key.
            Customer::lockForLimits($website->customer_id);
            $instanceIds = collect([
                ...StorageBucket::where('website_id', $website->id)->pluck('storage_instance_id'),
                ...StorageKey::where('website_id', $website->id)->pluck('storage_instance_id'),
            ])->unique()->sort()->values();
            foreach ($instanceIds as $id) {
                StorageInstance::lockForUpdate()->find($id);
            }
            foreach (StorageBucket::where('website_id', $website->id)->lockForUpdate()->get() as $bucket) {
                $bucket->update(['website_id' => null]);
            }
            $jobs = [];
            foreach (StorageKey::with('storageInstance')->where('website_id', $website->id)->lockForUpdate()->get() as $key) {
                $key->update(['website_id' => null]);
                if (in_array($key->storageInstance->status, [StorageInstance::FAILED, StorageInstance::REMOVING], true) || $key->status === StorageKey::REMOVING) {
                    continue;
                }
                StorageKeys::remove($key);
                $key->refresh();
                $jobs[] = StorageKeys::dispatch($key->storageInstance, $key->version, "Remove key {$key->name}");
            }

            return $jobs;
        });
    }

    /**
     * A bucket of the customer of the website that no website uses, with the status "ready" or
     * "creating", and its storage instance, with locks.
     *
     * @return array{0: StorageBucket, 1: StorageInstance}
     *
     * @throws ValidationException
     */
    private static function freeBucket(Website $website, string $bucketId): array
    {
        $message = 'Select a bucket of the customer of the website that no website uses, with the status "ready" or "creating".';
        $bucket = StorageBucket::where('customer_id', $website->customer_id)->find($bucketId);
        if (! $bucket) {
            throw ValidationException::withMessages(['bucketId' => $message]);
        }
        // The locks are in the order of the other requests: the storage instance, then the bucket.
        $instance = StorageKeys::lock($bucket->storageInstance);
        StorageBuckets::checkUsable($instance, 'bucketId');
        $bucket = StorageBucket::lockForUpdate()->findOrFail($bucket->id);
        if ($bucket->website_id !== null || ! in_array($bucket->status, [StorageBucket::READY, StorageBucket::CREATING], true)) {
            throw ValidationException::withMessages(['bucketId' => $message]);
        }

        return [$bucket, $instance->load('server')];
    }

    /** A free name for the key of a website: "Website <host name>". */
    private static function keyName(StorageInstance $instance, Website $website): string
    {
        $base = mb_substr("Website {$website->name}", 0, 94);
        $name = $base;
        for ($n = 2; $instance->storageKeys()->where('name', $name)->exists(); $n++) {
            $name = "{$base} ({$n})";
        }

        return $name;
    }

    /**
     * Refuses variables of the website with the names of the storage variables: values and
     * references to a secret manager. A variable of the project or of the environment with
     * such a name stays: the storage variable replaces it (AgentClient). Variables::checkCount
     * counts the storage variables while the storage is on.
     *
     * @param  array<string, mixed>  $variables
     *
     * @throws ValidationException
     */
    private static function checkUserVariables(array $variables, string $field): void
    {
        $clash = array_values(array_intersect(array_keys($variables), self::VARIABLES));
        if ($clash !== []) {
            $key = $field === 'website' ? $field : "{$field}.{$clash[0]}";
            throw ValidationException::withMessages([$key => 'The storage of the website sets '.implode(', ', $clash).'. Remove the variable of the website first, or turn off the storage.']);
        }
    }

    /**
     * Refuses the storage for a website that would have more variables than the agent permits:
     * the variables of its project, of its environment and of the website, with the storage
     * variables.
     *
     * @throws ValidationException
     */
    private static function checkCount(Website $website): void
    {
        $max = InputRules::MAX_ENVIRONMENT_VARIABLES;
        if (count(array_unique([...array_keys(Variables::forWebsite($website)), ...self::VARIABLES])) > $max) {
            throw ValidationException::withMessages(['website' => "A website can have {$max} environment variables, with the variables of its project and the ".count(self::VARIABLES).' variables of the storage. Remove some variables first.']);
        }
    }
}
