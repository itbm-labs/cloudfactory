<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\Storage\StorageBuckets;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The S3 keys of the customers (docs/storage.md#the-keys). A key is in one storage instance,
 * and can use only the buckets of its grants. The answer of a new key has the secret key, one
 * time only.
 */
class StorageKeyController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return StorageKey::query()->with(['buckets', 'storageInstance.server'])->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): StorageKey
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
            ->orderBy('name')->orderBy('id')->get()->map(fn (StorageKey $k) => StorageKeys::present($k))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(StorageKeys::present($this->find($request, $id)));
    }

    /**
     * Makes a key. The key is in the storage instance of its buckets. A key with no grants is
     * in the storage instance of the request, or in the storage instance of the customer.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'customerId' => ['nullable', 'string'],
            'storageInstanceId' => ['nullable', 'string'],
            ...StorageKeys::grantRules(false),
        ]);
        $instance = $this->instanceFor($request, $data);
        abort_if($instance->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a key.');

        // The job is in the transaction that holds the lock on the storage instance. A removal
        // of the storage instance then cannot come between the key and its job.
        [$key, $secret, $job] = DB::transaction(function () use ($instance, $data) {
            $locked = StorageKeys::lock($instance);
            $grants = StorageKeys::grants($locked, $data['grants'] ?? []);
            [$key, $secret] = StorageKeys::make($locked, $data['name'], $grants);

            return [$key, $secret, $this->dispatch($locked, $key->version, "Create key {$key->name}")];
        });
        Audit::record($request, 'Created storage key', "{$instance->customer->name} {$key->name}", $instance->customer_id);

        return response()->json([
            'storageKey' => StorageKeys::present($key->fresh()),
            // The secret key is in this answer only.
            'secretKey' => $secret,
            'job' => new JobResource($job),
        ], 202);
    }

    /** Gives a key a new name or new grants. */
    public function update(Request $request, string $id): JsonResponse
    {
        $key = $this->find($request, $id);
        abort_if($key->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you change a key.');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            ...StorageKeys::grantRules(false),
        ]);
        $job = DB::transaction(function () use ($key, $data) {
            $locked = StorageKeys::lock($key->storageInstance);
            $grants = array_key_exists('grants', $data) ? StorageKeys::grants($locked, $data['grants']) : null;
            if (! StorageKeys::change($key, $data['name'] ?? null, $grants)) {
                return null;
            }
            $key->refresh();

            return $this->dispatch($locked, $key->version, "Change key {$key->name}");
        });
        Audit::record($request, 'Changed storage key', "{$key->customer->name} {$key->fresh()->name}", $key->customer_id);

        return response()->json(['storageKey' => StorageKeys::present($key->fresh()), 'job' => $job ? new JobResource($job) : null]);
    }

    /** Writes the keys again after the job of a key failed. */
    public function retry(Request $request, string $id): JsonResponse
    {
        $key = $this->find($request, $id);
        abort_if($key->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you change a key.');
        $job = DB::transaction(function () use ($key) {
            StorageKeys::retry($key);
            $key->refresh();

            return $this->dispatch($key->storageInstance, $key->version, "Write the keys again for key {$key->name}");
        });
        Audit::record($request, 'Wrote storage key again', "{$key->customer->name} {$key->name}", $key->customer_id);

        return response()->json(['storageKey' => StorageKeys::present($key), 'job' => new JobResource($job)], 202);
    }

    /** Removes a key. The panel removes the record when the agent wrote the other keys. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $key = $this->find($request, $id);
        $job = DB::transaction(function () use ($key) {
            StorageKeys::remove($key);
            $key->refresh();

            return $this->dispatch($key->storageInstance, $key->version, "Remove key {$key->name}");
        });
        Audit::record($request, 'Removed storage key', "{$key->customer->name} {$key->name}", $key->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * The storage instance of a new key: the storage instance of the request, of its first
     * bucket, or of the customer.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function instanceFor(Request $request, array $data): StorageInstance
    {
        $user = $request->user();
        $id = $data['storageInstanceId'] ?? null;
        if ($id === null && isset($data['grants'][0]['bucketId'])) {
            $id = StorageBucket::find($data['grants'][0]['bucketId'])?->storage_instance_id;
        }
        if ($id === null) {
            $customerId = $data['customerId'] ?? $user->customer_id;
            if (! $customerId || ! $user->canSeeCustomer($customerId)) {
                throw ValidationException::withMessages(['customerId' => 'Select a customer that you control.']);
            }
            $id = StorageBuckets::instanceOf($customerId)?->id;
            if ($id === null) {
                throw ValidationException::withMessages(['name' => 'This customer has no S3 storage. Make a bucket first.']);
            }
        }
        $instance = StorageInstance::with(['customer', 'server'])->find($id);
        if (! $instance || ! $user->canSeeCustomer($instance->customer_id)) {
            throw ValidationException::withMessages(['storageInstanceId' => 'Select a storage instance of a customer that you control.']);
        }

        return $instance;
    }

    private function dispatch(StorageInstance $instance, int $version, string $title): AgentJob
    {
        return $this->jobs->dispatch($instance->server, AgentAction::SetStorageKeys, [
            'storageInstance' => $instance->forAgent(),
            'keysVersion' => $version,
        ], $title, ref: StorageOutcome::REF.$instance->id, customerId: $instance->customer_id);
    }
}
