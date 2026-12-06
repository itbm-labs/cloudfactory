<?php

namespace App\Plans;

use App\Models\Customer;
use App\Models\Mailbox;
use App\Services\Mail;
use Illuminate\Validation\ValidationException;

/**
 * The mailboxes and the mail storage of the customers below a reseller count against the plan of
 * the reseller, with the mailboxes of the reseller itself, at all levels (docs/plans.md). Mail::
 * checkPlan() checks the plan of the customer itself, and then these totals.
 */
final class MailTotals
{
    /**
     * Refuses a mailbox that is not in the plan of a reseller above the customer, or in the plan
     * of the customer itself when it is a reseller: the number of mailboxes and the total size,
     * over all the customers below that reseller. Mail::locked() runs the check with the locks
     * of Customer::lockForLimits().
     *
     * @param  Mailbox|null  $except  A mailbox that gets a larger size. The check leaves out its
     *                                old size, and does not count it as a new mailbox.
     *
     * @throws ValidationException
     */
    public static function check(Customer $customer, int $quotaBytes, ?Mailbox $except = null): void
    {
        foreach (self::resellers($customer) as $reseller) {
            $plan = $reseller->plan;
            $others = Mailbox::whereIn('customer_id', $reseller->treeIds())->when($except, fn ($q) => $q->where('id', '!=', $except->id));
            if (! $except && $others->count() >= $plan->mailboxes) {
                throw ValidationException::withMessages(['localPart' => self::refusal($customer, $reseller, "allows {$plan->mailboxes} ".($plan->mailboxes === 1 ? 'mailbox' : 'mailboxes'), 'mailboxes')]);
            }
            $free = $plan->mail_storage_bytes - (int) $others->sum('quota_bytes');
            if ($quotaBytes > $free) {
                throw ValidationException::withMessages(['quotaBytes' => self::refusal($customer, $reseller, 'allows '.Mail::size($plan->mail_storage_bytes).' of mail storage', 'mail storage', ' '.Mail::size(max(0, $free)).' is free.')]);
            }
        }
    }

    /**
     * The message of a refusal of check(). Only the direct reseller is the provider of the
     * customer: the message does not show the plan or the free space of a reseller above it
     * (white label).
     */
    private static function refusal(Customer $customer, Customer $reseller, string $allows, string $more, string $free = ''): string
    {
        return match ($reseller->id) {
            $customer->id => "The {$reseller->plan->name} plan {$allows} in total, for you and your customers.{$free}",
            $customer->reseller_id => "The {$reseller->plan->name} plan of your provider {$allows} in total.{$free}",
            default => "Your provider has no space for more {$more}.",
        };
    }

    /**
     * The number of new mailboxes and the bytes that the customer can still add: the smallest
     * free space of its own plan and of the plan of each reseller of check().
     *
     * @return array{mailboxes: int, bytes: int}
     */
    public static function free(Customer $customer): array
    {
        $plan = $customer->plan;
        $mailboxes = $plan->mailboxes - $customer->mailboxes()->count();
        $bytes = $plan->mail_storage_bytes - (int) $customer->mailboxes()->sum('quota_bytes');
        foreach (self::resellers($customer) as $reseller) {
            $mailboxes = min($mailboxes, $reseller->plan->mailboxes - self::countFor($reseller));
            $bytes = min($bytes, $reseller->plan->mail_storage_bytes - self::storageFor($reseller));
        }

        return ['mailboxes' => max(0, $mailboxes), 'bytes' => max(0, $bytes)];
    }

    /** The number of mailboxes that count against the plan of a customer: for a reseller, also those of the customers below it. */
    public static function countFor(Customer $customer): int
    {
        return Mailbox::whereIn('customer_id', self::idsFor($customer))->count();
    }

    /** The total size of the mailboxes that count against the plan of a customer, as countFor(). */
    public static function storageFor(Customer $customer): int
    {
        return (int) Mailbox::whereIn('customer_id', self::idsFor($customer))->sum('quota_bytes');
    }

    /** @return list<string> */
    private static function idsFor(Customer $customer): array
    {
        return $customer->role === 'reseller' ? $customer->treeIds() : [$customer->id];
    }

    /**
     * The resellers whose plans count the mailboxes of the customer: the customer itself when it
     * is a reseller, and then each reseller above it, nearest first.
     *
     * @return list<Customer>
     */
    private static function resellers(Customer $customer): array
    {
        $above = $customer->reseller_id === null ? [] : $customer->ancestors()->load('plan')->all();

        return $customer->role === 'reseller' ? [$customer, ...$above] : $above;
    }
}
