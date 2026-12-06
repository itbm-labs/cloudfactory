<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\Storage\StorageBuckets;
use App\Services\Storage\StorageInstances;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageOutcome;
use App\Validation\Input;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The S3 buckets of the customers (docs/storage.md#buckets). The plan of the customer limits
 * the number of buckets (storage_buckets). The first bucket of a customer also makes its
 * storage instance, with the S3 storage of its plan (storage_bytes).
 *
 * Each user that can see the customer, with the scope storage:write, makes and removes its
 * buckets.
 */
class StorageBucketController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return StorageBucket::query()->with('storageInstance.server')->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): StorageBucket
    {
        return $this->visible($request)->with('customer')->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'customerId' => ['nullable', 'string'],
            'storageInstanceId' => ['nullable', 'string'],
        ]);

        return response()->json(['data' => $this->visible($request)
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('storageInstanceId'), fn ($q, $id) => $q->where('storage_instance_id', $id))
            ->orderBy('name')->get()->map(fn (StorageBucket $b) => StorageBuckets::present($b))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(StorageBuckets::present($this->find($request, $id)));
    }

    /**
     * Makes a bucket. With no storage instance, the bucket goes in the storage instance of the
     * customer, and a customer with none gets one.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', Input::rule('storageBucket')],
            'customerId' => ['nullable', 'string'],
            'storageInstanceId' => ['nullable', 'string'],
            ...StorageBuckets::corsRules(false),
        ]);
        $instance = null;
        if (isset($data['storageInstanceId'])) {
            $instance = StorageInstance::find($data['storageInstanceId']);
            if (! $instance || ! $user->canSeeCustomer($instance->customer_id)) {
                throw ValidationException::withMessages(['storageInstanceId' => 'Select a storage instance of a customer that you control.']);
            }
            $customerId = $instance->customer_id;
        } else {
            $customerId = $data['customerId'] ?? $user->customer_id;
        }
        if (! $customerId || ! $user->canSeeCustomer($customerId)) {
            throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
        }
        $customer = Customer::findOrFail($customerId);
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a bucket.');
        $origins = array_values($data['corsOrigins'] ?? []);
        StorageBuckets::checkOrigins($customer, $origins);

        ['bucket' => $bucket, 'created' => $created, 'instance' => $instance, 'job' => $job, 'instanceJob' => $instanceJob]
            = StorageBuckets::create($customer, $data['name'], $instance, ['cors_origins' => $origins]);
        if ($created) {
            Audit::record($request, 'Created storage instance', "{$customer->name} {$instance->server->name}", $customer->id);
        }
        Audit::record($request, 'Created bucket', "{$customer->name} {$bucket->name}", $customer->id);

        return response()->json([
            'storageBucket' => StorageBuckets::present($bucket->setRelation('storageInstance', $instance)),
            'storageInstance' => $created ? StorageInstances::present($instance) : null,
            'job' => new JobResource($job),
            'instanceJob' => $instanceJob ? new JobResource($instanceJob) : null,
        ], 202);
    }

    /**
     * Gives a bucket new CORS origins. The job sets them in SeaweedFS. When the job fails, the
     * bucket gets its old origins again.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $bucket = $this->find($request, $id);
        $data = $request->validate(StorageBuckets::corsRules(true));
        abort_if($bucket->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you change a bucket.');
        $job = StorageBuckets::changeCors($bucket, array_values($data['corsOrigins']));
        if ($job) {
            Audit::record($request, 'Changed bucket', "{$bucket->customer->name} {$bucket->name}: CORS origins", $bucket->customer_id);
        }

        return response()->json(['storageBucket' => StorageBuckets::present($bucket->fresh('storageInstance.server')), 'job' => $job ? new JobResource($job) : null]);
    }

    /** Makes a bucket again after its job failed. */
    public function retry(Request $request, string $id): JsonResponse
    {
        $bucket = $this->find($request, $id);
        abort_if($bucket->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a bucket.');
        // The locks are in the order of destroy: the storage instance, then the bucket.
        [$bucket, $job] = DB::transaction(function () use ($bucket) {
            $instance = StorageKeys::lock($bucket->storageInstance);
            $locked = StorageBucket::lockForUpdate()->findOrFail($bucket->id)->setRelations($bucket->getRelations());
            if ($locked->status !== StorageBucket::FAILED) {
                throw ValidationException::withMessages(['storageBucket' => 'Only a bucket that the panel could not make can be made again.']);
            }
            StorageBuckets::checkUsable($instance, 'storageBucket');
            $locked->update(['status' => StorageBucket::CREATING]);

            return [$locked, $this->dispatch($locked, $instance, "Create bucket {$locked->name}")];
        });
        Audit::record($request, 'Created bucket again', "{$bucket->customer->name} {$bucket->name}", $bucket->customer_id);

        return response()->json(['storageBucket' => StorageBuckets::present($bucket), 'job' => new JobResource($job)], 202);
    }

    /**
     * Removes a bucket and its objects. The agent first removes the grants for the bucket from
     * the keys. The panel removes the record when the job succeeds (StorageOutcome).
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $bucket = $this->find($request, $id);
        $job = DB::transaction(function () use ($bucket) {
            $instance = StorageKeys::lock($bucket->storageInstance);
            $bucket = StorageBucket::lockForUpdate()->findOrFail($bucket->id);
            if ($bucket->status === StorageBucket::REMOVING) {
                throw ValidationException::withMessages(['storageBucket' => 'The panel removes this bucket.']);
            }
            if ($bucket->website_id !== null) {
                throw ValidationException::withMessages(['storageBucket' => 'A website uses this bucket. Turn off the storage of the website first.']);
            }
            // The job that makes the bucket and the removal could run in the wrong order.
            if ($bucket->status === StorageBucket::CREATING) {
                throw ValidationException::withMessages(['storageBucket' => 'The panel makes this bucket. Wait until the bucket is ready, then remove it.']);
            }
            // A storage instance that failed does not operate. A job of the bucket would start
            // SeaweedFS again.
            StorageBuckets::checkUsable($instance, 'storageBucket');
            $previous = $bucket->status;
            $bucket->update(['status' => StorageBucket::REMOVING]);

            return $this->jobs->dispatch($instance->server, AgentAction::DeleteStorageBucket, [
                'storageInstance' => $instance->forAgent(),
                'bucket' => $bucket->name,
                'storageBucket' => $bucket->id,
                'previousStatus' => $previous,
                'keysVersion' => StorageKeys::nextVersion($instance),
            ], "Remove bucket {$bucket->name}", ref: StorageOutcome::REF.$instance->id, customerId: $bucket->customer_id);
        });
        Audit::record($request, 'Removed bucket', "{$bucket->customer->name} {$bucket->name}", $bucket->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    private function dispatch(StorageBucket $bucket, StorageInstance $instance, string $title): AgentJob
    {
        return StorageBuckets::dispatch($bucket, $instance, $title);
    }
}
