<?php

namespace App\Plans;

use App\Models\Customer;
use App\Models\Website;

/**
 * The totals of a reseller: the websites, database servers, mailboxes, mail storage, DNS zones
 * and named networks of the reseller and of all customers below it, at all depths, count
 * against the plan of the reseller (docs/resellers.md#totals). CPU, memory and disk are limits
 * of each website, and the panel does not add them.
 */
final class TreeTotals
{
    /**
     * The customers whose resources count against the plan of the customer: for a reseller,
     * its whole tree.
     *
     * @return list<string>
     */
    public static function ids(Customer $customer): array
    {
        return $customer->role === 'reseller' ? $customer->treeIds() : [$customer->id];
    }

    /** The number of websites that count against the plan of the customer. */
    public static function websites(Customer $customer): int
    {
        return Website::whereIn('customer_id', self::ids($customer))->count();
    }

    /**
     * The message when the plan of $reseller has no space for a resource of $customer. $reseller
     * is the customer itself or a reseller above it. The message names only a reseller that the
     * reader knows, and never the name of a plan of a reseller that is not the reader's own
     * account: a plan of a sub-reseller can carry the name of the reseller above it.
     */
    public static function refusal(Customer $customer, Customer $reseller, string $allows, string $more, string $free = ''): string
    {
        if (ProviderNames::isOwn($customer, $reseller)) {
            return "The {$reseller->plan->name} plan {$allows} in total, for you and your customers.{$free}";
        }
        if (ProviderNames::knows($customer, $reseller)) {
            return "The plan of {$reseller->name} {$allows} in total.{$free}";
        }

        return ProviderNames::provider($customer)." has no space for more {$more}.";
    }
}
