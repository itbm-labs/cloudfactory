<?php

namespace App\Services\Storage;

use App\Models\Customer;
use App\Models\Plan;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Services\Mail;
use Illuminate\Validation\ValidationException;

/**
 * The plan limits of the storage (docs/plans.md): the number of buckets (storage_buckets) and
 * the disk space of the storage instances (storage_bytes) of a customer. The callers hold the
 * lock on the row of the customer.
 */
class StorageLimits
{
    /**
     * Refuses a new bucket when the plan of the customer allows no more buckets. For a customer
     * of a reseller, the plan of the reseller also limits the total of the reseller and its
     * customers, as for the database servers.
     *
     * @throws ValidationException
     */
    public static function checkBuckets(Customer $customer, string $field = 'name'): void
    {
        $allowed = $customer->plan->limit('storage_buckets');
        if ($allowed === 0) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan does not include S3 storage. Ask your provider for a different plan."]);
        }
        if (StorageBucket::where('customer_id', $customer->id)->count() >= $allowed) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan allows {$allowed} ".self::plural($allowed).'. Remove a bucket, or ask for a larger plan.']);
        }
        if ($customer->reseller_id || $customer->role === 'reseller') {
            $reseller = $customer->reseller_id ? Customer::with('plan')->lockForUpdate()->findOrFail($customer->reseller_id) : $customer;
            $total = $reseller->plan->limit('storage_buckets');
            if (StorageBucket::whereIn('customer_id', self::resellerCustomerIds($reseller))->count() >= $total) {
                throw ValidationException::withMessages([$field => $customer->reseller_id
                    ? "The {$reseller->plan->name} plan of your provider allows {$total} ".self::plural($total).' in total.'
                    : "The {$reseller->plan->name} plan allows {$total} ".self::plural($total).' in total, for you and your customers.']);
            }
        }
    }

    /**
     * The disk limit of the storage instance that the panel makes for the first bucket of a
     * customer: the free S3 storage of its plan.
     *
     * @throws ValidationException
     */
    public static function freeDisk(Customer $customer, string $field = 'name'): int
    {
        $free = $customer->plan->limit('storage_bytes') - self::usedDisk($customer);
        if ($free < StorageInstance::MIN_DISK) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan has no free S3 storage for a new storage instance. A storage instance needs ".Mail::size(StorageInstance::MIN_DISK).'.']);
        }

        return $free;
    }

    /**
     * Refuses a disk limit of a storage instance when the disk limits of all storage instances
     * of the customer are more than the S3 storage of its plan.
     *
     * @throws ValidationException
     */
    public static function checkDisk(Customer $customer, int $diskBytes, ?StorageInstance $except = null, string $field = 'limits.diskBytes'): void
    {
        $allowed = $customer->plan->limit('storage_bytes');
        $free = $allowed - self::usedDisk($customer, $except);
        if ($diskBytes > $free) {
            throw ValidationException::withMessages([$field => "The {$customer->plan->name} plan of {$customer->name} allows ".Mail::size($allowed).' of S3 storage. '.Mail::size(max(0, $free)).' is free. Give the customer a different plan, or a smaller disk.']);
        }
    }

    /**
     * Refuses a new plan for a customer when the plan has fewer buckets or less S3 storage than
     * the customer uses (CustomerController::checkPlanHasSpace).
     *
     * @throws ValidationException
     */
    public static function checkPlanHasSpace(Customer $customer, Plan $plan): void
    {
        $ids = $customer->role === 'reseller' ? self::resellerCustomerIds($customer) : [$customer->id];
        $buckets = StorageBucket::whereIn('customer_id', $ids)->count();
        $allowed = $plan->limit('storage_buckets');
        if ($buckets > $allowed) {
            throw ValidationException::withMessages(['planId' => "The {$plan->name} plan allows {$allowed} ".self::plural($allowed).". {$customer->name} has {$buckets}."]);
        }
        if (self::usedDisk($customer) > $plan->limit('storage_bytes')) {
            throw ValidationException::withMessages(['planId' => "The storage instances of {$customer->name} have more disk space than the S3 storage of the {$plan->name} plan."]);
        }
    }

    /** The total of the disk limits of the storage instances of a customer. */
    public static function usedDisk(Customer $customer, ?StorageInstance $except = null): int
    {
        return (int) StorageInstance::where('customer_id', $customer->id)
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->get()->sum(fn (StorageInstance $i) => (int) ($i->limits['diskBytes'] ?? 0));
    }

    private static function plural(int $n): string
    {
        return $n === 1 ? 'bucket' : 'buckets';
    }

    /** @return list<string> */
    private static function resellerCustomerIds(Customer $reseller): array
    {
        return Customer::where('id', $reseller->id)->orWhere('reseller_id', $reseller->id)->pluck('id')->all();
    }
}
