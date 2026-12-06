<?php

namespace App\Plans\Features;

use App\Plans\PlanLimit;

/**
 * The number of S3 buckets of a customer (docs/storage.md). For a reseller, the number is the
 * total of the reseller and its customers. 0 turns S3 storage off.
 */
class StorageBuckets extends PlanLimit
{
    public function key(): string
    {
        return 'storage_buckets';
    }

    public function label(): string
    {
        return 'S3 buckets';
    }

    public function description(): string
    {
        return 'The number of S3 buckets of the customer. 0 turns S3 storage off.';
    }

    public function default(): int
    {
        return 0;
    }

    public function max(): int
    {
        return 1000;
    }
}
