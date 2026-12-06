<?php

namespace Database\Seeders\Demo;

use App\Models\Website;

/**
 * Visitor statistics (docs/visitor-statistics.md). The website and the shop of Acme Ltd have the
 * statistics on. The demonstration agent gives their days (App\Demo\DemoVisitorStats).
 */
class VisitorStatsSeeder extends AreaSeeder
{
    public function run(): void
    {
        // The base query keeps the time of the last change of the websites.
        Website::whereIn('name', ['acme.example.com', 'shop.acme.example.com'])->toBase()->update(['visitor_stats' => true]);
    }
}
