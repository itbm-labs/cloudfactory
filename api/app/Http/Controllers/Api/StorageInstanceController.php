<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Server;
use App\Models\StorageInstance;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\Storage\StorageBuckets;
use App\Services\Storage\StorageInstances;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageLimits;
use App\Services\Storage\StorageOutcome;
use App\Services\Storage\StorageServers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The storage instances of the customers (docs/storage.md). A storage instance is one SeaweedFS
 * process of one customer on one storage server, with its own limits.
 *
 * - An administrator makes, changes and removes the storage instances.
 * - A reseller and a website owner see the storage instances of their customers.
 */
class StorageInstanceController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return StorageInstance::query()->with('server')->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    private function find(Request $request, string $id): StorageInstance
    {
        return $this->visible($request)->with('customer')->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'customerId' => ['nullable', 'string'],
            'serverId' => ['nullable', 'string'],
        ]);

        return response()->json(['data' => $this->visible($request)
            ->when($request->query('customerId'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('serverId'), fn ($q, $id) => $q->where('server_id', $id))
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (StorageInstance $i) => StorageInstances::present($i))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(StorageInstances::present($this->find($request, $id)));
    }

    public function store(Request $request): JsonResponse
    {
        self::refuseNonAdministrator($request);
        $data = $request->validate([
            'customerId' => ['required', 'string', 'exists:customers,id'],
            'serverId' => ['nullable', 'string', 'exists:servers,id'],
            ...StorageInstances::limitRules(),
        ]);
        $customer = Customer::findOrFail($data['customerId']);
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a storage instance.');
        $server = isset($data['serverId']) ? Server::findOrFail($data['serverId']) : StorageInstances::host($customer);
        $limits = isset($data['limits']) ? StorageInstances::limits($data['limits']) : null;

        $instance = StorageInstances::make($customer, $server, $limits);
        $job = $this->dispatch($instance, ['create' => true], "Create storage instance of {$customer->name}");
        StorageKeys::writeAgain($instance, null, "Write the keys of the storage instance of {$customer->name}");
        Audit::record($request, 'Created storage instance', "{$customer->name} {$server->name}", $customer->id);

        return response()->json(['storageInstance' => StorageInstances::present($instance->load('server')), 'job' => new JobResource($job)], 202);
    }

    /** Gives a storage instance new limits. New limits restart the SeaweedFS process. */
    public function update(Request $request, string $id): JsonResponse
    {
        self::refuseNonAdministrator($request);
        $instance = $this->find($request, $id);
        $data = $request->validate([...StorageInstances::limitRules(), 'limits' => ['required', 'array']]);
        $limits = StorageInstances::limits($data['limits']);
        $job = DB::transaction(function () use ($instance, $limits) {
            $customer = Customer::lockForLimits($instance->customer_id);
            $instance = self::lock($instance);
            self::refuseRemoved($instance);
            if ($limits == $instance->limits) {
                return null;
            }
            self::refuseOpenChange($instance);
            StorageLimits::checkDisk($customer, $limits['diskBytes'], $instance);
            // A storage instance that failed possibly has no data on the server. The change
            // makes it again with the new limits, as "Try again" does.
            if ($instance->status === StorageInstance::FAILED) {
                self::checkMakeable($instance);

                return $this->makeAgain($instance, "Create storage instance of {$customer->name}", ['limits' => $limits]);
            }
            // When the job fails, the panel goes back to the limits of "previous".
            $previous = ['limits' => $instance->limits];
            $instance->update(['limits' => $limits]);

            return $this->dispatch($instance, ['previous' => $previous], "Change storage instance of {$customer->name}");
        });
        $instance->refresh();
        Audit::record($request, 'Changed storage instance', "{$instance->customer->name} {$instance->server->name}", $instance->customer_id);

        return response()->json(['storageInstance' => StorageInstances::present($instance), 'job' => $job ? new JobResource($job) : null]);
    }

    /** Makes a storage instance again after its first job failed. */
    public function retry(Request $request, string $id): JsonResponse
    {
        self::refuseNonAdministrator($request);
        $instance = $this->find($request, $id);
        if ($instance->status !== StorageInstance::FAILED) {
            throw ValidationException::withMessages(['storageInstance' => 'Only a storage instance that the panel could not make can be made again.']);
        }
        $job = DB::transaction(function () use ($instance) {
            $locked = self::lock($instance);
            if ($locked->status !== StorageInstance::FAILED) {
                throw ValidationException::withMessages(['storageInstance' => 'Only a storage instance that the panel could not make can be made again.']);
            }
            self::checkMakeable($locked);
            self::refuseOpenChange($locked);

            return $this->makeAgain($locked, "Create storage instance of {$instance->customer->name}");
        });
        $instance->refresh();
        Audit::record($request, 'Created storage instance again', "{$instance->customer->name} {$instance->server->name}", $instance->customer_id);

        return response()->json(['storageInstance' => StorageInstances::present($instance), 'job' => new JobResource($job)], 202);
    }

    /** Removes a storage instance. The agent stops the SeaweedFS process and removes its data. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        self::refuseNonAdministrator($request);
        $instance = $this->find($request, $id);
        // The lock on the storage instance stops a new bucket or key at the same time: their
        // jobs are in the transaction that holds the same lock.
        $job = DB::transaction(function () use ($instance) {
            $locked = self::lock($instance);
            self::refuseRemoved($locked);
            self::refuseOpenChange($locked);
            // The panel removes the record when the job succeeds (StorageOutcome).
            $previous = $locked->status;
            $locked->update(['status' => StorageInstance::REMOVING]);

            return $this->jobs->dispatch($locked->server, AgentAction::DeleteStorageInstance, ['storageInstance' => $locked->id, 'previousStatus' => $previous],
                "Remove storage instance of {$locked->customer->name}", ref: StorageOutcome::REF.$locked->id, customerId: $locked->customer_id);
        });
        $instance->refresh();
        Audit::record($request, 'Removed storage instance', "{$instance->customer->name} {$instance->server->name}", $instance->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Makes a storage instance that failed again, then its buckets and its keys: the job that
     * failed possibly removed a part of the data. The caller holds the lock of the storage
     * instance.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeAgain(StorageInstance $instance, string $title, array $attributes = []): AgentJob
    {
        $instance->update(['status' => StorageInstance::STARTING, ...$attributes]);
        $job = $this->dispatch($instance, ['create' => true], $title);
        StorageBuckets::makeAgain($instance);

        return $job;
    }

    private static function checkMakeable(StorageInstance $instance): void
    {
        abort_if($instance->customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you make a storage instance.');
        StorageServers::checkReady($instance->server, 'storageInstance');
    }

    /** @param  array<string, mixed>  $extra */
    private function dispatch(StorageInstance $instance, array $extra, string $title): AgentJob
    {
        return $this->jobs->dispatch($instance->server, AgentAction::SetStorageInstance, ['storageInstance' => $instance->forAgent(), ...$extra],
            $title, ref: StorageOutcome::REF.$instance->id, customerId: $instance->customer_id);
    }

    private static function refuseNonAdministrator(Request $request): void
    {
        abort_unless($request->user()->isAdministrator(), 403, 'Only an administrator can change storage instances.');
    }

    /**
     * The storage instance with a lock on its row, read again. The server is read again too:
     * the recovery of a lost server possibly moved the storage instance (StorageRecovery).
     */
    private static function lock(StorageInstance $instance): StorageInstance
    {
        return StorageKeys::lock($instance)->setRelations($instance->getRelations())->load('server');
    }

    private static function refuseRemoved(StorageInstance $instance): void
    {
        if ($instance->status === StorageInstance::REMOVING) {
            throw ValidationException::withMessages(['storageInstance' => 'The panel removes this storage instance.']);
        }
    }

    /**
     * One change at a time: the panel goes back to the limits from before a change that
     * failed, and a second change in the same time would make that record wrong.
     */
    private static function refuseOpenChange(StorageInstance $instance): void
    {
        $open = AgentJob::where('ref', StorageOutcome::REF.$instance->id)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages(['storageInstance' => 'A change of this storage instance is in progress. Wait until it is complete.']);
        }
    }
}
