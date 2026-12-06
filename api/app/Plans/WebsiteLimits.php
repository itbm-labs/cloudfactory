<?php

namespace App\Plans;

use Closure;

/**
 * The rules of the limits of a website that a plan and an administrator can set in addition to
 * CPU, memory, disk, disk I/O and processes (FR-202). The limits are in the object "limits" of
 * the plan and of the website, and the agent applies them (SetLimits).
 *
 * - "diskIops": the read and the write operations of each second on the disk. 0 or none is no
 *   limit. The agent applies it to the disk image of the website, or to the disk of the
 *   websites when it knows that disk, as for disk I/O.
 * - "inodes": the number of files and directories. 0 or none is 1 for each 4 KiB of the disk
 *   limit, and not less than 65536. The agent applies it with a user quota of the website, in
 *   its disk image or on the file system of the websites.
 *
 * The report of the agent gives the limits that the server does not apply to each website
 * (UsageRecorder::NOT_APPLIED_LIMITS). The panel applies the bandwidth limit (BandwidthBlocks).
 */
final class WebsiteLimits
{
    public const MAX_IOPS = 1000000;

    /** The smallest inode limit that is not 0. A smaller limit stops most applications. */
    public const MIN_INODES = 10000;

    public const MAX_INODES = 2000000000;

    /** @return array<string, list<mixed>> The rules of the limits, with the prefix of the field. */
    public static function rules(string $prefix = 'limits.'): array
    {
        return [
            $prefix.'diskIops' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_IOPS],
            $prefix.'inodes' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_INODES, self::minimum(...)],
        ];
    }

    private static function minimum(string $attribute, mixed $value, Closure $fail): void
    {
        if ((int) $value > 0 && (int) $value < self::MIN_INODES) {
            $fail('Enter 0 for the limit from the disk space, or '.number_format(self::MIN_INODES).' files or more.');
        }
    }
}
