<?php

namespace Database\Seeders\Demo;

use App\Models\Plan;

/**
 * A plan that the sample reseller Northwind Agency made for its customers. It fits in the Agency
 * plan of the reseller. No customer has it yet, so the other sample data does not change.
 */
class ResellerPlanSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    public function run(): void
    {
        $agency = $this->customer('ops@northwind.example.com');
        Plan::create([
            'name' => 'Northwind Small',
            'reseller_id' => $agency->id,
            'websites' => 5,
            'mailboxes' => 25,
            'mail_storage_bytes' => 10 * self::GB,
            'databases' => 10,
            'database_servers' => 2,
            'dns_zones' => 5,
            'networks' => 1,
            'database_limits' => ['vcpus' => 1, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 5 * self::GB],
            'php_extensions' => ['opcache', 'intl', 'gd', 'zip', 'exif', 'mysqli', 'pdo_mysql'],
            'limits' => ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 20 * self::GB, 'diskIoBytesPerSecond' => 50 * self::MB, 'processes' => 100, 'bandwidthBytes' => 200 * self::GB],
        ]);
    }
}
