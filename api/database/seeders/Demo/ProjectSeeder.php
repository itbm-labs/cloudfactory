<?php

namespace Database\Seeders\Demo;

use App\Models\DatabaseServer;
use App\Models\Project;
use App\Models\Website;

/**
 * Projects (docs/projects.md). Acme Ltd has the project "Shop" with the environments
 * "production", "staging" and "preview", and the project "Dashboard". Harbour Books, a
 * customer of the reseller, has the project "Bookshop". The project and the environments have
 * shared variables.
 */
class ProjectSeeder extends AreaSeeder
{
    public function run(): void
    {
        $acme = $this->customer('it@acme.example.com');
        $shop = Project::create([
            'customer_id' => $acme->id, 'name' => 'Shop', 'description' => 'The online shop, its API and its workers.',
            'environment' => ['MAIL_FROM_ADDRESS' => 'shop@acme.example.com', 'SENTRY_DSN' => 'https://demo@sentry.example.com/12'],
        ]);
        $production = $shop->environments()->create(['name' => 'production', 'environment' => ['APP_ENV' => 'production', 'LOG_LEVEL' => 'warning']]);
        $staging = $shop->environments()->create(['name' => 'staging', 'environment' => ['APP_ENV' => 'staging', 'LOG_LEVEL' => 'debug']]);
        $shop->environments()->create(['name' => 'preview', 'environment' => ['APP_ENV' => 'preview']]);
        foreach (['shop.acme.example.com', 'api.acme.example.com'] as $name) {
            $this->website($name)->update(['project_environment_id' => $production->id]);
        }
        foreach (['orders', 'queue'] as $prefix) {
            $this->websiteWithPrefix($prefix)->update(['project_environment_id' => $production->id]);
        }
        $this->website('storefront.acme.example.com')->update(['project_environment_id' => $staging->id]);
        foreach (DatabaseServer::where('customer_id', $acme->id)->whereIn('engine', ['mariadb', 'valkey'])->where('name', 'like', '%-1')->get() as $server) {
            $server->forceFill(['project_environment_id' => $production->id])->save();
        }

        $dashboard = Project::create(['customer_id' => $acme->id, 'name' => 'Dashboard', 'description' => 'The Next.js dashboard for the staff.']);
        $live = $dashboard->environments()->create(['name' => 'production']);
        $this->website('dashboard.acme.example.com')->update(['project_environment_id' => $live->id]);

        $books = Project::create([
            'customer_id' => $this->customer('it@harbourbooks.example.net')->id, 'name' => 'Bookshop',
            'environment' => ['SHOP_CURRENCY' => 'GBP'],
        ]);
        $books->environments()->create(['name' => 'production']);
        $this->website('harbourbooks.example.net')->update(['project_environment_id' => $books->environments()->first()->id]);
    }

    /** A private website or a worker: its name is its network name, which starts with the short name. */
    private function websiteWithPrefix(string $prefix): Website
    {
        return Website::where('name', 'like', $prefix.'-%')->orderBy('name')->firstOrFail();
    }
}
