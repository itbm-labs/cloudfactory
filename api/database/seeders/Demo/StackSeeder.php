<?php

namespace Database\Seeders\Demo;

use App\Models\DatabaseServer;
use App\Models\Network;
use App\Models\Project;
use App\Models\StackMember;
use App\Models\Website;
use App\Services\Networks;
use App\Services\Stacks\StackFile;
use App\Validation\InputRules;

/**
 * Stacks (docs/stacks.md). A stack made the websites and the database servers of the project
 * "Shop" of Acme Ltd, in the network "shop". The stored file has the names of the variables, not
 * the values, and a preview of it changes nothing. The website api.acme.example.com is in the
 * same environment, but a person made it: an apply with prune does not remove it.
 */
class StackSeeder extends AreaSeeder
{
    public function run(): void
    {
        $acme = $this->customer('it@acme.example.com');
        $project = Project::where(['customer_id' => $acme->id, 'name' => 'Shop'])->firstOrFail();
        $network = Network::create(['customer_id' => $acme->id, 'name' => 'shop', 'is_default' => false]);
        $websites = [
            'web' => $this->website('shop.acme.example.com'),
            'orders' => $this->websiteWithPrefix('orders'),
            'queue' => $this->websiteWithPrefix('queue'),
        ];
        $servers = [];
        foreach (['mariadb-1', 'valkey-1'] as $name) {
            $servers[$name] = DatabaseServer::where(['customer_id' => $acme->id, 'name' => $name])->firstOrFail();
        }

        // The values that the stack gave from the references ${mariadb-1.host} and others.
        $redis = ['REDIS_HOST' => Networks::hostOf($servers['valkey-1']), 'REDIS_PORT' => (string) Networks::portOf('valkey')];
        $websites['orders']->update(['environment' => ['DB_HOST' => Networks::hostOf($servers['mariadb-1']), 'DB_PORT' => (string) Networks::portOf('mariadb')] + $redis]);
        $websites['queue']->update(['environment' => $redis]);

        $file = ['network' => $network->name, 'websites' => [], 'databaseServers' => []];
        foreach ($websites as $key => $website) {
            Networks::addMember($network, $website);
            StackMember::create(['project_id' => $project->id, 'type' => StackMember::WEBSITE, 'name' => $key, 'website_id' => $website->id]);
            $file['websites'][$key] = self::entry($website);
        }
        foreach ($servers as $key => $server) {
            Networks::addMember($network, $server);
            StackMember::create(['project_id' => $project->id, 'type' => StackMember::DATABASE_SERVER, 'name' => $key, 'database_server_id' => $server->id]);
            $file['databaseServers'][$key] = ['engine' => $server->engine];
        }
        StackMember::create(['project_id' => $project->id, 'type' => StackMember::NETWORK, 'name' => $network->name, 'network_id' => $network->id]);
        $project->forceFill(['stack_source' => StackFile::objects($file), 'stack_applied_at' => now()])->save();
    }

    /** The website in the stack file: the values of the website, and the names of its variables with no values. */
    private static function entry(Website $website): array
    {
        $image = $website->image;
        $entry = ['kind' => $website->kind ?? Website::PUBLIC];
        if ($website->isPublic()) {
            $entry['domain'] = $website->name;
        }
        $entry['runtime'] = [
            'family' => $image->family,
            'version' => in_array($image->family, InputRules::PHP_RUNTIMES, true) ? $image->php_version : $image->runtime_version,
        ];
        if ($website->application) {
            $entry['application'] = $website->application;
        }
        if ($website->command) {
            $entry['command'] = $website->command;
        }
        $entry['environment'] = array_fill_keys(array_keys($website->variables()), null);

        return $entry;
    }

    /** A private website or a worker: its name is its network name, which starts with the short name. */
    private function websiteWithPrefix(string $prefix): Website
    {
        return Website::where('name', 'like', $prefix.'-%')->orderBy('name')->firstOrFail();
    }
}
