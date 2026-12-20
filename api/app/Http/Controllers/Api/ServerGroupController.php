<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JoinToken;
use App\Models\ProviderServer;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\Placement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Server groups and the placement of new websites (docs/server-groups.md). Only an
 * administrator uses these routes.
 */
class ServerGroupController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => ServerGroup::withCount(['servers', 'plans'])->orderBy('name')->get()->map(fn (ServerGroup $g) => self::present($g))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(self::rules(null));
        $group = ServerGroup::create([
            'name' => $data['name'],
            'description' => self::description($data),
            'placement' => $data['placement'] ?? Placement::FEWEST_WEBSITES,
            'reserved' => (bool) ($data['reserved'] ?? false),
        ]);
        Audit::record($request, 'Created server group', $group->name);

        return response()->json(self::present($group->loadCount(['servers', 'plans'])), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $group = ServerGroup::findOrFail($id);
        $data = $request->validate(self::rules($group));
        $group->update([
            ...(isset($data['name']) ? ['name' => $data['name']] : []),
            ...(array_key_exists('description', $data) ? ['description' => self::description($data)] : []),
            ...(isset($data['placement']) ? ['placement' => $data['placement']] : []),
            ...(isset($data['reserved']) ? ['reserved' => (bool) $data['reserved']] : []),
        ]);
        Audit::record($request, 'Changed server group', $group->name);

        return response()->json(self::present($group->loadCount(['servers', 'plans'])));
    }

    /**
     * A group with servers or plans stays: move the servers and change the plans first. The
     * unused join tokens of the group stop: a server that joins with one would get no group.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $group = DB::transaction(function () use ($id) {
            // The lock stops a change that puts a server or a plan in the group meanwhile.
            $group = ServerGroup::lockForUpdate()->findOrFail($id);
            $servers = $group->servers()->count();
            if ($servers > 0) {
                throw ValidationException::withMessages(['group' => "The server group {$group->name} has {$servers} ".($servers === 1 ? 'server' : 'servers').'. Move the servers to a different group, or remove them from the group, first.']);
            }
            $plans = $group->plans()->orderBy('name')->pluck('name');
            if ($plans->isNotEmpty()) {
                throw ValidationException::withMessages(['group' => "These plans use the server group {$group->name}: {$plans->join(', ')}. Select a different group for the plans first."]);
            }
            // The deletion of the token would stop the join of a server at a provider.
            if (ProviderServer::whereIn('state', ProviderServer::WAITING)->whereHas('joinToken', fn ($q) => $q->where('server_group_id', $group->id))->exists()) {
                throw ValidationException::withMessages(['group' => "A server that the panel creates at a provider joins the server group {$group->name}. Wait until it joins, or remove it, first."]);
            }
            JoinToken::where('server_group_id', $group->id)->whereNull('used_at')->delete();
            $group->delete();

            return $group;
        });
        Audit::record($request, 'Removed server group', $group->name);

        return response()->json(null, 204);
    }

    /** The placement policy of the plans with no server group. */
    public function placement(): JsonResponse
    {
        return response()->json(['policy' => Placement::defaultPolicy()]);
    }

    public function setPlacement(Request $request): JsonResponse
    {
        $data = $request->validate(['policy' => ['required', Rule::in(Placement::POLICIES)]]);
        Setting::put(Placement::SETTING, ['policy' => $data['policy']]);
        Audit::record($request, 'Changed placement of new websites', $data['policy']);

        return response()->json(['policy' => Placement::defaultPolicy()]);
    }

    private static function rules(?ServerGroup $group): array
    {
        $required = $group ? 'sometimes' : 'required';

        return [
            // "Europe" and "europe" are the same name: the command line finds a group by its name.
            'name' => [$required, 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail) use ($group) {
                $taken = ServerGroup::when($group, fn ($q) => $q->whereKeyNot($group->id))->pluck('name')
                    ->contains(fn (string $name) => mb_strtolower($name) === mb_strtolower((string) $value));
                if ($taken) {
                    $fail('A server group with this name exists already.');
                }
            }],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'placement' => ['sometimes', Rule::in(Placement::POLICIES)],
            // Only the plans with this group can use the servers of a reserved group.
            'reserved' => ['sometimes', 'boolean'],
        ];
    }

    private static function description(array $data): ?string
    {
        $text = trim((string) ($data['description'] ?? ''));

        return $text === '' ? null : $text;
    }

    public static function present(ServerGroup $g): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'description' => $g->description,
            'placement' => $g->placement,
            'reserved' => (bool) $g->reserved,
            // The number of servers in the group, and of the plans that use it.
            'servers' => $g->servers_count ?? $g->servers()->count(),
            'plans' => $g->plans_count ?? $g->plans()->count(),
            'createdAt' => $g->created_at?->toIso8601String(),
        ];
    }
}
