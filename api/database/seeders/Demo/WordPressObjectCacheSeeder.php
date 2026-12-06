<?php

namespace Database\Seeders\Demo;

use App\Models\Database;
use App\Models\DatabaseServer;

/**
 * The object cache of WordPress (docs/wordpress.md#object-cache). The website of Acme has the
 * object cache on, with its Valkey database in the Valkey database server of Acme on its server,
 * and the plugin Redis Object Cache.
 */
class WordPressObjectCacheSeeder extends AreaSeeder
{
    public function run(): void
    {
        $website = $this->website('acme.example.com');
        $server = DatabaseServer::where(['customer_id' => $website->customer_id, 'server_id' => $website->server_id, 'engine' => Database::VALKEY])->orderBy('port')->first();
        $site = $website->wordpress;
        if (! $server || ! $site) {
            return;
        }
        $name = $website->unix_user.'_wpcache';
        $database = $website->databases()->create(['engine' => Database::VALKEY, 'name' => $name, 'number' => 3, 'key_count' => 4210, 'size_bytes' => 0, 'database_server_id' => $server->id]);
        $user = $website->databaseUsers()->create(['engine' => Database::VALKEY, 'name' => $name, 'access' => 'website', 'database_server_id' => $server->id]);
        $user->databases()->attach($database->id, ['privileges' => 'readwrite']);
        $plugins = array_values(array_filter($site->plugins ?? [], fn ($p) => ($p['name'] ?? '') !== 'redis-cache'));
        $plugins[] = ['name' => 'redis-cache', 'title' => 'Redis Object Cache', 'status' => 'active', 'version' => '3.0.2', 'update' => null];
        $site->update(['object_cache' => true, 'object_cache_database_id' => $database->id, 'plugins' => $plugins]);
    }
}
