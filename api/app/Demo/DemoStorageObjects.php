<?php

namespace App\Demo;

use App\Models\StorageBucket;
use App\Services\Storage\StorageObjects;

/**
 * The objects of the buckets in the demonstration mode. The panel sends no request to a storage
 * server. Each bucket has two objects and the folder "uploads/" with two objects. A removal
 * changes nothing. The links point at the S3 endpoint of the sample storage server.
 */
class DemoStorageObjects extends StorageObjects
{
    /** The objects of each folder: the name, the size in bytes and the time of the last change. */
    private const OBJECTS = [
        '' => [['logo.png', 48213, '2026-11-02T08:14:09Z'], ['price-list.pdf', 182044, '2026-11-18T16:40:51Z']],
        'uploads/' => [['banner.jpg', 731904, '2026-11-25T10:02:33Z'], ['team.jpg', 402177, '2026-11-25T10:02:41Z']],
    ];

    public function list(StorageBucket $bucket, string $prefix = '', ?string $token = null): array
    {
        $data = array_map(fn (array $o) => [
            'key' => $prefix.$o[0],
            'size' => $o[1],
            'lastModified' => $o[2],
            'etag' => md5($bucket->name.'/'.$prefix.$o[0]),
        ], self::OBJECTS[$prefix] ?? []);

        return ['data' => $data, 'prefixes' => $prefix === '' ? ['uploads/'] : [], 'nextToken' => null];
    }

    public function delete(StorageBucket $bucket, string $key): void {}
}
