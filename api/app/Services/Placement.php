<?php

namespace App\Services;

use App\Models\Image;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Models\UsageAlert;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The server of a new website (docs/server-groups.md).
 *
 * The candidates are the servers with the web role that can do work and that accept new
 * websites. A plan with a server group uses only the servers of its group. A plan with no group
 * uses each server that is not in a reserved group.
 *
 * A server that the panel can connect to comes first: the jobs of a different server fail. Then
 * a healthy server comes before a degraded server. In each of these tiers, the policy selects the
 * server: the policy of the group of the plan, or the default policy of the panel.
 *
 * - "fewest-websites": the server with the fewest websites.
 * - "least-load": the server with the lowest load in the last 30 minutes. The load is the higher
 *   of the average CPU use and the average memory use, in percent of the server. Two servers with
 *   the same load in whole percent: the server with fewer websites. A server with no usage
 *   samples comes after the servers with a load, by the number of websites.
 * - "random": a random server.
 *
 * The image of a pack goes only to a server whose agent loaded the pack. A caller can give a
 * preference, for example the servers that can install an app: a server with the preference comes
 * first, when one can run the image.
 */
class Placement
{
    public const FEWEST_WEBSITES = 'fewest-websites';

    public const LEAST_LOAD = 'least-load';

    public const RANDOM = 'random';

    /** The policies, in the order that the panel shows them. */
    public const POLICIES = [
        self::FEWEST_WEBSITES,
        self::LEAST_LOAD,
        self::RANDOM,
    ];

    /** The setting with the default policy of the panel: {"policy": "least-load"}. */
    public const SETTING = 'placement';

    /** "least-load" uses the usage samples of this time, in minutes. */
    public const LOAD_MINUTES = 30;

    /**
     * The server for a new website of the plan with the image. Null when no server is a
     * candidate. A plan with a server group gets a server of the group or an error, never a
     * server outside the group. Only an administrator sees the name of the group in the error:
     * the customers and the resellers do not see the server groups.
     *
     * @param  (Closure(Server): bool)|null  $prefer  True for a server that comes first.
     *
     * @throws ValidationException
     */
    public static function forWebsite(Plan $plan, Image $image, bool $administrator = false, ?Carbon $now = null, ?Closure $prefer = null): ?Server
    {
        $groupId = $plan->placementGroupId();
        $group = $groupId ? ServerGroup::find($groupId) : null;
        $servers = Server::whereJsonContains('roles', 'web')->whereIn('state', Server::WORKING)->where('accepts_websites', true)
            ->when($group,
                fn ($q) => $q->where('server_group_id', $group->id),
                fn ($q) => self::outsideReservedGroups($q))
            ->withCount('websites')
            ->orderByRaw('case when connection_error is null then 0 else 1 end')
            ->orderByRaw("case when state = 'healthy' then 0 else 1 end")->orderBy('websites_count')->get();
        if ($group && $servers->isEmpty()) {
            throw ValidationException::withMessages(['serverId' => $administrator
                ? "No server in the server group {$group->name} of the plan {$plan->name} can get a new website now. An administrator must add a server to the group, or turn on \"Accept new websites\" for a server of the group."
                : "No server can get a new website of the plan {$plan->name} now. An administrator must add a server for the plan."]);
        }
        $servers = match ($group?->placement ?? self::defaultPolicy()) {
            self::LEAST_LOAD => self::byLoad($servers, $now ?? Carbon::now()),
            self::RANDOM => self::shuffled($servers),
            default => $servers,
        };

        return ($prefer ? $servers->first(fn (Server $s) => $s->canRun($image) && $prefer($s)) : null)
            ?? $servers->first(fn (Server $s) => $s->canRun($image)) ?? $servers->first();
    }

    /**
     * Keeps the servers in no group and the servers of the groups that are not reserved. With a
     * group, also keeps the servers of that group: a plan with a reserved group can use them.
     */
    public static function outsideReservedGroups(Builder $query, ?string $groupId = null): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('server_group_id')
            ->orWhereIn('server_group_id', ServerGroup::where('reserved', false)->select('id'))
            ->when($groupId, fn ($q) => $q->orWhere('server_group_id', $groupId)));
    }

    /** The default policy of the panel, for the plans with no server group. */
    public static function defaultPolicy(): string
    {
        $policy = Setting::get(self::SETTING, [])['policy'] ?? null;

        return in_array($policy, self::POLICIES, true) ? $policy : self::FEWEST_WEBSITES;
    }

    /** The tier of a server: connected and healthy first. */
    private static function tier(Server $s): int
    {
        return ($s->connection_error === null ? 0 : 2) + ($s->state === 'healthy' ? 0 : 1);
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, Server>
     */
    private static function byLoad(Collection $servers, Carbon $now): Collection
    {
        $loads = self::loads($servers->modelKeys(), $now);

        return $servers->sortBy(fn (Server $s) => [
            self::tier($s),
            isset($loads[$s->id]) ? 0 : 1,
            $loads[$s->id] ?? 0,
            $s->websites_count,
        ])->values();
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, Server>
     */
    private static function shuffled(Collection $servers): Collection
    {
        return $servers->groupBy(fn (Server $s) => self::tier($s))->sortKeys()->flatMap(fn (Collection $tier) => $tier->shuffle())->values();
    }

    /**
     * The load of each server with usage samples in the last LOAD_MINUTES: the higher of the
     * average CPU use and the average memory use, in whole percent. The agent reports the two
     * in percent of the server (UsageRecorder).
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private static function loads(array $ids, Carbon $now): array
    {
        if ($ids === []) {
            return [];
        }
        $from = UsageRecorder::bucket($now->copy()->subMinutes(self::LOAD_MINUTES), UsageRecorder::FINE)->format('Y-m-d H:i:s');
        $loads = [];
        foreach (DB::table('usage_samples')->where(['subject_type' => UsageAlert::SERVER, 'resolution' => UsageRecorder::FINE])->whereIn('subject_id', $ids)->where('bucket_at', '>=', $from)
            ->groupBy('subject_id')->selectRaw('subject_id, SUM(samples) AS n, SUM(cpu_sum) AS cpu, SUM(memory_sum) AS memory')->get() as $r) {
            if ((int) $r->n > 0) {
                $loads[$r->subject_id] = (int) round(max((float) $r->cpu, (float) $r->memory) / (int) $r->n);
            }
        }

        return $loads;
    }
}
