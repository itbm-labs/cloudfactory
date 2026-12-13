<?php

namespace Database\Seeders\Demo;

use App\Enums\DomainKind;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\User;
use App\Models\Website;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Hash;

/**
 * A second level of resellers: Fjord Web Studio is a reseller below Northwind Agency, with a plan
 * that Northwind made, its own plan for its customers and one customer with a website
 * (docs/resellers.md). Fjord sets no host names, so its customers get those of the panel.
 */
class SubResellerSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    public function run(): void
    {
        $northwind = $this->customer('ops@northwind.example.com');
        $fjord = new Customer([
            'name' => 'Fjord Web Studio',
            'email' => 'studio@fjordweb.example.net',
            'role' => 'reseller',
            'plan_id' => $this->plan('Northwind Small')->id,
            'reseller_id' => $northwind->id,
            // Northwind can give Starter, so it lets Fjord give it too.
            'plan_ids' => [$this->plan('Starter')->id],
            'branding' => ['name' => 'Fjord Web', 'colour' => '#6d28d9'],
        ]);
        $fjord->created_at = now()->subDays(90);
        $fjord->save();

        // It fits in the Northwind Small plan of Fjord.
        $mini = Plan::create([
            'name' => 'Fjord Mini',
            'reseller_id' => $fjord->id,
            'websites' => 2,
            'mailboxes' => 10,
            'mail_storage_bytes' => 2 * self::GB,
            'databases' => 5,
            'database_servers' => 1,
            'dns_zones' => 2,
            'networks' => 0,
            'database_limits' => ['vcpus' => 0.5, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 2 * self::GB],
            'php_extensions' => ['opcache', 'intl', 'gd', 'zip', 'mysqli', 'pdo_mysql'],
            'limits' => ['vcpus' => 0.5, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 5 * self::GB, 'diskIoBytesPerSecond' => 25 * self::MB, 'processes' => 50, 'bandwidthBytes' => 50 * self::GB],
        ]);

        $birch = new Customer([
            'name' => 'Birch Florist',
            'email' => 'hello@birchflorist.example.org',
            'role' => 'owner',
            'plan_id' => $mini->id,
            'reseller_id' => $fjord->id,
        ]);
        $birch->created_at = now()->subDays(60);
        $birch->save();

        $password = Hash::make(DemoSeeder::PASSWORD);
        User::create(['name' => 'Freya Fjord', 'email' => 'freya@fjordweb.example.net', 'password' => $password, 'role' => Role::Reseller, 'customer_id' => $fjord->id]);
        User::create(['name' => 'Bo Birch', 'email' => 'bo@birchflorist.example.org', 'password' => $password, 'role' => Role::Owner, 'customer_id' => $birch->id]);

        $name = 'birchflorist.example.org';
        $website = new Website([
            'name' => $name, 'application' => 'WordPress', 'customer_id' => $birch->id, 'server_id' => $this->server('web-2')->id, 'plan_id' => $mini->id,
            'image_id' => $this->image('FrankenPHP · PHP 8.5')->id, 'unix_user' => DemoSeeder::unixUser($name), 'status' => 'running',
            'extensions' => ['opcache', 'intl', 'gd', 'zip'], 'php_ini' => ['memory_limit' => '256M', 'upload_max_filesize' => '64M'],
            'limits' => $mini->limits, 'document_root' => '.',
            'usage' => ['cpuPercent' => 3, 'memoryBytes' => 190 * self::MB, 'diskBytes' => 1400 * self::MB, 'processes' => 9],
        ]);
        $website->created_at = now()->subDays(55);
        $website->updated_at = now()->subHours(30);
        $website->save();
        $website->domains()->create([
            'name' => $name, 'kind' => DomainKind::Primary, 'verification_token' => 'cf-demo', 'verified_at' => now(), 'dns_points_here' => true,
            'certificate_state' => 'valid', 'certificate_expires_at' => now()->addDays(40),
        ]);
    }
}
