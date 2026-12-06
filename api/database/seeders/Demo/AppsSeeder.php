<?php

namespace Database\Seeders\Demo;

use App\Demo\StableValues;
use App\Models\DatabaseServer;
use App\Models\Pack;
use App\Models\Plan;
use App\Models\PluginKey;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Plans\PlanFeatures;
use App\Services\Apps\Apps;
use App\Services\Packs\PackManifest;
use App\Services\Plugins\Signatures;

/**
 * Apps (docs/packs.md#the-app-contract-cf-app1). The app pack of Cloudfactory in
 * plugins/packs/joomla adds Joomla, with a database. The release does not sign app packs yet, so
 * the administrator signed it with an own trusted key. web-1 and web-2 loaded it, and their
 * agents install apps. Each plan allows 5 websites with an app. A website of Acme Ltd has Joomla.
 */
class AppsSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    public function run(): void
    {
        // The app pack of Joomla of the repository, with no change.
        $manifest = (string) file_get_contents(base_path('../plugins/packs/joomla/pack.json'));
        $private = StableValues::ecKey('app pack key');
        $public = openssl_pkey_get_details($private)['key'];
        $key = PluginKey::create(['name' => 'Example Hosting Ltd', 'public_key' => $public, 'fingerprint' => Signatures::fingerprint($public)]);
        openssl_sign($manifest, $signature, $private, OPENSSL_ALGO_SHA256);
        $spec = PackManifest::parse($manifest);
        $pack = Pack::create([
            'slug' => $spec['slug'], 'kind' => $spec['kind'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'description' => $spec['description'], 'manifest' => $manifest, 'signature' => base64_encode($signature),
            'public_key' => $public, 'plugin_key_id' => $key->id, 'signer' => $key->name,
            'user_id' => $this->user('admin@example.com')->id,
        ]);
        foreach (['web-1', 'web-2'] as $name) {
            $server = $this->server($name);
            $server->update([
                'agent_packs' => [...($server->agent_packs ?? []), ['slug' => 'joomla', 'version' => '1.0.0']],
                'agent_features' => [...($server->agent_features ?? []), Apps::FEATURE],
            ]);
        }
        foreach (Plan::orderBy('name')->get() as $plan) {
            $plan->update(['features' => PlanFeatures::merge([Apps::LIMIT => 5], $plan->features ?? [])]);
        }
        $this->joomla($pack, $manifest, $spec['app']);
    }

    /**
     * The old website of Acme Ltd has Joomla, with a PostgreSQL database. The panel installed
     * the app when it made the website. The install is complete: the website has its database
     * and the cron job of the app. The website is stopped.
     *
     * @param  array<string, mixed>  $app
     */
    private function joomla(Pack $pack, string $manifest, array $app): void
    {
        $website = Website::where('name', 'old.acme.example.com')->firstOrFail();
        $website->update(['application' => 'Joomla', 'document_root' => $app['documentRoot']]);
        $databaseServer = DatabaseServer::where(['customer_id' => $website->customer_id, 'server_id' => $website->server_id, 'engine' => 'postgresql'])->firstOrFail();
        $database = $website->databases()->create(['engine' => 'postgresql', 'name' => $website->unix_user.'_app', 'size_bytes' => 38 * self::MB, 'database_server_id' => $databaseServer->id]);
        $user = $website->databaseUsers()->create(['engine' => 'postgresql', 'name' => $database->name, 'access' => 'website', 'database_server_id' => $databaseServer->id]);
        $user->databases()->attach($database->id, ['privileges' => 'readwrite']);
        foreach ($app['cron'] as $cron) {
            $website->cronJobs()->create(['schedule' => $cron['schedule'], 'command' => $cron['command'], 'enabled' => true]);
        }
        WebsiteApp::create([
            'website_id' => $website->id, 'pack_id' => $pack->id, 'slug' => $pack->slug, 'name' => $pack->name, 'pack_version' => $pack->version,
            'app_version' => $app['version'], 'manifest_sha256' => hash('sha256', $manifest), 'runtime' => 'apache-php-fpm', 'engine' => 'postgresql',
            'database_id' => $database->id, 'status' => WebsiteApp::READY, 'admin_user' => 'olu', 'admin_path' => $app['adminPath'],
            'cron' => $app['cron'], 'backup' => $app['backup'], 'restore' => $app['restore'],
            'secrets' => ['secret' => hash('sha256', 'demo-joomla-secret'), 'named' => []], 'installed_at' => $website->created_at->copy()->addMinutes(10),
        ]);
    }
}
