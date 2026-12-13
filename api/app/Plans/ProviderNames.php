<?php

namespace App\Plans;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\User;

/**
 * The names in a refusal about the plan of a reseller (docs/resellers.md#totals). The reader is
 * the signed-in user, or the customer itself when no user is signed in (a job, a webhook or a
 * command). A message names a reseller only when the reader knows it: an administrator knows
 * all, and a user knows its own account, the customers below it and its own provider
 * (PlanAccess::knownMakers). Thus a customer does not learn the resellers above its provider.
 */
final class ProviderNames
{
    /** True when $reseller is the account of the reader. */
    public static function isOwn(Customer $customer, Customer $reseller): bool
    {
        $user = self::reader();

        return $reseller->id === ($user === null ? $customer->id : $user->customer_id);
    }

    /** True when the reader can know the name of $reseller. */
    public static function knows(Customer $customer, Customer $reseller): bool
    {
        $user = self::reader();
        $known = $user === null ? [...$customer->treeIds(), $customer->reseller_id] : PlanAccess::knownMakers($user);

        return $known === null || in_array($reseller->id, $known, true);
    }

    /** The name of the provider of the reader: the direct reseller of its account. */
    public static function provider(Customer $customer): string
    {
        $account = self::reader()?->customer ?? $customer;

        return $account->reseller?->name ?? 'Your provider';
    }

    /** The sentence after "The X plan does not include …", for the plan of $customer itself. */
    public static function askForPlan(Customer $customer): string
    {
        $user = self::reader();
        if ($user !== null && ($user->isAdministrator() || ($customer->reseller_id !== null && $user->customer_id === $customer->reseller_id))) {
            return 'Select a different plan.';
        }
        if ($user === null || $user->customer_id === $customer->id || $customer->reseller === null) {
            return 'Ask your provider for a different plan.';
        }

        return "Ask {$customer->reseller->name} for a different plan.";
    }

    /**
     * The message when WebsiteController::canChoosePlan() refuses a plan for a $thing ("website",
     * "database server") of $customer. $verb is "select" or "change".
     */
    public static function planChoiceRefusal(Customer $customer, string $verb, string $thing): string
    {
        $user = self::reader();
        if ($user === null || $user->role !== Role::Reseller) {
            return "Only an administrator or your reseller can {$verb} the plan.";
        }
        if ($customer->reseller_id === $user->customer_id) {
            return 'Select a plan that you can give to your customers.';
        }
        if ($customer->id === $user->customer_id) {
            $provider = $customer->reseller?->name;

            return 'Only an administrator'.($provider ? " or {$provider}" : '')." can {$verb} the plan of your {$thing}s.";
        }

        return "Only an administrator or {$customer->reseller?->name} can {$verb} the plan of a {$thing} of {$customer->name}.";
    }

    private static function reader(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
