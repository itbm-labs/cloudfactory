<?php

namespace Database\Seeders\Demo;

use App\Services\EdgePages;
use App\Services\WebsiteAccess;

/**
 * The maintenance mode, the page cache, the panel-only mode, the static copy and the pages of the
 * brands (docs/edge.md). The storefront of Acme is in maintenance mode, and the office of Acme can
 * see it. The visitors of the website of Acme get its static copy from the page cache, which does
 * not keep the member pages. Only panel users can open the dashboard of Acme. Northwind Agency
 * has its own texts for the maintenance page and for the first page of a new website.
 */
class EdgeSeeder extends AreaSeeder
{
    public function run(): void
    {
        $this->website('storefront.acme.example.com')->update(['edge' => ['maintenance' => [
            'enabled' => true,
            'allow' => ['192.0.2.10'],
            'message' => "We are adding the new spring collection.\n\nThe shop opens again at 14:00.",
            'since' => now()->subMinutes(40)->toIso8601ZuluString(),
        ]]]);
        $acme = $this->website('acme.example.com');
        $acme->update(['edge' => [
            'cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => ['/members/']],
            'static' => ['serving' => true, 'publishedAt' => now()->subHours(2)->toIso8601String(), 'files' => 214],
            'access' => WebsiteAccess::withKey($acme),
        ]]);
        $dashboard = $this->website('dashboard.acme.example.com');
        $dashboard->update(['edge' => ['access' => WebsiteAccess::change($dashboard, true)]]);
        EdgePages::save($this->customer('ops@northwind.example.com'), [
            'maintenance' => ['title' => 'Back soon', 'message' => 'Northwind is updating this website. Please try again in a few minutes.'],
            'newWebsite' => ['message' => 'Northwind Agency made this website. Your new pages come soon.'],
        ]);
    }
}
