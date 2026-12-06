<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Http\Resources\WebsiteResource;
use App\Models\AgentJob;
use App\Models\DeletedWebsite;
use App\Models\Snapshot;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\WebsiteRebuild;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * G15: the deleted websites that a user can restore while their backups stay
 * (docs/installation.md#restore-a-deleted-website). An administrator and a reseller can restore a
 * website. An owner can restore a website when the plan has the switch "self_restore".
 */
class DeletedWebsiteController extends Controller
{
    public function __construct(private WebsiteRebuild $rebuild) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['customerId' => ['nullable', 'string']]);

        return response()->json(['data' => $this->visible($request)
            ->when($request->query('customerId'), fn (Builder $q, $id) => $q->where('customer_id', $id))
            ->where('remove_after', '>', now())
            // A website that the panel removes now is not in the list until the removal is complete.
            ->where(fn (Builder $q) => $q->whereNotNull('rebuild')->orWhereNotIn('id', Website::query()->select('id')))
            ->with('customer')->latest('deleted_at')->limit(200)->get()
            ->map(fn (DeletedWebsite $d) => self::present($d, $request))->values()]);
    }

    /** Starts the restore, or starts the step that failed again ("Try again"). */
    public function restore(Request $request, string $id): JsonResponse
    {
        $deleted = $this->visible($request)->with('customer')->findOrFail($id);
        PlanFeatures::requireForOwner($request->user(), $deleted->customer, 'self_restore');
        // The restore makes the website and its databases again.
        foreach (($deleted->record['databases'] ?? []) ? ['websites:write', 'databases:write'] : ['websites:write'] as $scope) {
            abort_unless($request->user()->tokenCan($scope), 403, "This restore needs a token with the scope {$scope}.");
        }
        if (is_array($deleted->rebuild)) {
            $website = $this->rebuild->retry($deleted);
            $notes = [];
        } else {
            ['website' => $website, 'notes' => $notes] = $this->rebuild->start($deleted, $request->user());
            Audit::record($request, 'Restored deleted website', $deleted->name, $deleted->customer_id);
        }
        $job = AgentJob::whereKey(array_values($deleted->fresh()?->rebuild['jobs'] ?? []))->latest()->first() ?? $website->jobs()->first();

        return response()->json([
            'website' => new WebsiteResource($website->fresh(['image', 'domains'])),
            'job' => $job ? new JobResource($job) : null,
            'notes' => $notes,
        ], 202);
    }

    private function visible(Request $request): Builder
    {
        $ids = $request->user()->visibleCustomerIds();

        return DeletedWebsite::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('customer_id', $ids));
    }

    /** @return array<string, mixed> */
    public static function present(DeletedWebsite $d, Request $request): array
    {
        $record = $d->record;
        $backup = collect($record['snapshots'] ?? [])->where('part', Snapshot::WEBSITE)->sortByDesc('created_at')->first();
        $rebuild = $d->rebuild;

        return [
            'id' => $d->id,
            'name' => $d->name,
            'kind' => $d->kind,
            'customerId' => $d->customer_id,
            'customerName' => $d->customer?->name,
            'serverId' => $d->server_id,
            'domains' => array_values(array_column($record['domains'] ?? [], 'name')),
            'databases' => array_values(array_column($record['databases'] ?? [], 'name')),
            // The time of the newest backup of the files: a restore has the data of that time.
            'backupAt' => $backup ? Carbon::parse($backup['created_at'])->toIso8601String() : null,
            'deletedAt' => $d->deleted_at->toIso8601String(),
            'removeAfter' => $d->remove_after->toIso8601String(),
            // Null before a restore. "error" is not null when a step of the restore failed.
            'restore' => is_array($rebuild) ? ['step' => $rebuild['step'] ?? null, 'error' => $rebuild['error'] ?? null] : null,
            'canRestore' => $request->user()->role !== Role::Owner || ($d->customer && PlanFeatures::allows($d->customer, 'self_restore')),
        ];
    }
}
