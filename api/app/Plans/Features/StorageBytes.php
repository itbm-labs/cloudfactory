<?php

namespace App\Plans\Features;

use App\Plans\PlanLimit;

/**
 * The disk space for the S3 buckets of a customer (docs/storage.md): the total of the disk
 * limits of the storage instances of the customer. The panel gives this disk limit to the
 * storage instance that it makes with the first bucket.
 */
class StorageBytes extends PlanLimit
{
    public function key(): string
    {
        return 'storage_bytes';
    }

    public function label(): string
    {
        return 'S3 storage';
    }

    public function description(): string
    {
        return 'The disk space for all S3 buckets of the customer.';
    }

    /** 10 GB: the default disk limit of a storage instance. */
    public function default(): int
    {
        return 10 * 1024 ** 3;
    }

    public function unit(): string
    {
        return 'bytes';
    }

    public function max(): int
    {
        return 1024 ** 5;
    }
}
