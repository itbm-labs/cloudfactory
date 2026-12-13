<?php

namespace App\Plans;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Who sees, makes, changes and gets a plan (docs/plans.md).
 *
 * - An administrator makes the plans of the provider, and can change each plan.
 * - A reseller makes plans for the customers below it. It can change and delete only the plans
 *   that it made. Each plan of a reseller must fit in the plan of the reseller (ResellerPlanFit).
 * - A plan of a reseller is only for the customers below that reseller, and for their websites
 *   and database servers. Not for the reseller itself, and not for a different customer.
 */
final class PlanAccess
{
    /**
     * Audit batch 3, finding 5: the IDs of the plans that a user sees, or null for all plans. An
     * administrator sees all plans. A reseller sees the plans that it can give, the plans of the
     * customers below it and the plans that the resellers below it made. An owner sees only its
     * own plan.
     *
     * @return list<string>|null
     */
    public static function visibleIds(User $user): ?array
    {
        if ($user->isAdministrator()) {
            return null;
        }
        $customer = $user->customer;
        if (! $customer) {
            return [];
        }
        if ($user->role !== Role::Reseller) {
            return [$customer->plan_id];
        }

        $tree = $customer->treeIds();

        return array_values(array_unique([
            ...$customer->givablePlanIds(),
            ...Customer::whereIn('id', $tree)->pluck('plan_id')->all(),
            // A refusal of ResellerPlanFit can name a plan that a reseller below made.
            ...Plan::whereIn('reseller_id', $tree)->orderBy('id')->pluck('id')->all(),
        ]));
    }

    /**
     * The reseller of a new plan: null for an administrator, the customer of a reseller. Other
     * users cannot make plans.
     */
    public static function resellerOfNew(User $user): ?string
    {
        if ($user->isAdministrator()) {
            return null;
        }
        abort_unless($user->role === Role::Reseller && $user->customer_id !== null, 403, 'Only administrators and resellers can make plans.');

        return $user->customer_id;
    }

    /**
     * The plan that the user changes or deletes. An administrator can change each plan. A
     * reseller can change only the plans that it made: a plan that it cannot see gives 404, and
     * a plan that it sees but did not make gives 403. Other users get 403 before the panel looks
     * for the plan, so that the answer does not tell which plans exist.
     */
    public static function findToChange(User $user, string $id): Plan
    {
        if ($user->isAdministrator()) {
            return Plan::findOrFail($id);
        }
        abort_unless($user->role === Role::Reseller && $user->customer_id !== null, 403, 'Only administrators and resellers can change plans.');
        $plan = Plan::with('reseller')->whereKey($id)->whereIn('id', self::visibleIds($user))->firstOrFail();
        if ($plan->reseller_id !== $user->customer_id) {
            // The maker of a plan above the provider stays hidden: the provider gives the plan.
            $provider = $user->customer->reseller;
            $refusal = match (true) {
                $provider !== null && $plan->reseller_id === $provider->id => "{$provider->name} made this plan.",
                $plan->reseller_id === null || $user->customer->ancestors()->contains('id', $plan->reseller_id) => $provider ? "{$provider->name} gives you this plan." : 'Your provider made this plan.',
                default => ($plan->reseller->name ?? 'A different reseller').' made this plan.',
            };
            abort(403, "{$refusal} You can change and delete only the plans that you made.");
        }

        return $plan;
    }

    /**
     * The resellers that a user can know as the maker of a plan, or null for all: the user
     * itself, the customers below it and its own provider. An owner below a reseller of a
     * reseller does not learn the name of the reseller at the top (white label).
     *
     * @return list<string>|null
     */
    public static function knownMakers(User $user): ?array
    {
        if ($user->isAdministrator()) {
            return null;
        }
        $customer = $user->customer;

        return $customer === null ? [] : array_values(array_filter([...$customer->treeIds(), $customer->reseller_id]));
    }

    /**
     * Removes the reseller that made a plan from the answer, when the user must not know it.
     *
     * @param  array<string, mixed>  $presented  The plan of PlanController::present().
     * @param  list<string>|null  $makers  The resellers of knownMakers().
     * @return array<string, mixed>
     */
    public static function hideMaker(array $presented, ?array $makers): array
    {
        if ($makers !== null && $presented['resellerId'] !== null && ! in_array($presented['resellerId'], $makers, true)) {
            $presented['resellerId'] = null;
            $presented['resellerName'] = null;
        }

        return $presented;
    }

    /**
     * Removes the server group of a plan from the answer for a user that is not an
     * administrator. The resellers and the owners do not see the server groups
     * (docs/server-groups.md).
     *
     * @param  array<string, mixed>  $presented  The plan of PlanController::present().
     * @return array<string, mixed>
     */
    public static function hideServerGroup(array $presented, User $user): array
    {
        if (! $user->isAdministrator()) {
            $presented['serverGroupId'] = null;
        }

        return $presented;
    }

    /**
     * True when a customer below the reseller $resellerId can have the plan, or a website or a
     * database server of that customer: a plan of the provider, or a plan of that reseller or of
     * a reseller above it. $resellerId is null for a customer of the provider.
     */
    public static function allowedBelow(Plan $plan, ?string $resellerId): bool
    {
        if ($plan->reseller_id === null || $plan->reseller_id === $resellerId) {
            return true;
        }
        $reseller = $resellerId === null ? null : Customer::find($resellerId);

        return $reseller !== null && $reseller->ancestors()->contains('id', $plan->reseller_id);
    }

    /**
     * Refuses a plan of a reseller for a customer that is not below that reseller. Also for an
     * administrator. $resellerId is the reseller of the customer, or null.
     *
     * @throws ValidationException
     */
    public static function refuseOutside(string $planId, ?string $resellerId, string $field): void
    {
        $plan = Plan::with('reseller')->find($planId);
        if ($plan !== null && ! self::allowedBelow($plan, $resellerId)) {
            $owner = $plan->reseller->name ?? 'a reseller';
            throw ValidationException::withMessages([$field => "{$owner} made the {$plan->name} plan. Only the customers of {$owner} can have it."]);
        }
    }

    /**
     * Refuses to delete a plan that a customer, a website or a database server has, or that a
     * reseller can give (the allowed plans that an administrator or a reseller sets for a
     * reseller). Also a plan that an open change of a database server needs: when the job fails,
     * the database server goes back to the plan that it had (JobOutcome).
     *
     * @throws ValidationException
     */
    public static function refuseInUse(Plan $plan): void
    {
        // The payload is encrypted, so the panel reads it in PHP. Few jobs are open at a time.
        $change = AgentJob::where('action', AgentAction::SetDatabaseServer->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->whereNotNull('database_server_id')->get()
            ->first(fn (AgentJob $job) => ($job->payload['previous']['planId'] ?? null) === $plan->id);
        if ($change !== null) {
            $name = DatabaseServer::whereKey($change->database_server_id)->value('name') ?? 'a database server';
            throw ValidationException::withMessages(['plan' => "A change of the database server {$name} from the {$plan->name} plan is in progress. Wait until it is complete, and then delete this plan."]);
        }
        $users = array_filter([
            'customers' => Customer::where('plan_id', $plan->id)->count(),
            'resellers' => Customer::whereJsonContains('plan_ids', $plan->id)->count(),
            'websites' => $plan->websites()->count(),
            'database servers' => $plan->databaseServers()->count(),
        ]);
        if ($users === []) {
            return;
        }
        $parts = [];
        foreach ($users as $noun => $count) {
            $parts[] = $count.' '.($count === 1 ? rtrim($noun, 's') : $noun).($noun === 'resellers' ? ' can give it' : '');
        }
        $list = count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)).' and '.end($parts) : $parts[0];
        $total = array_sum($users);
        throw ValidationException::withMessages(['plan' => "The {$plan->name} plan has {$total} ".($total === 1 ? 'user' : 'users').": {$list}. Give them a different plan, and then delete this plan."]);
    }
}
