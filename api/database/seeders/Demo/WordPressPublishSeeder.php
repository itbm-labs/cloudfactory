<?php

namespace Database\Seeders\Demo;

use App\Models\Server;
use App\Services\WordPress;
use App\Services\WordPressPublish;

/**
 * The publish of a staging copy to its live site (docs/wordpress.md). The agents of the servers
 * with WordPress can publish a staging copy.
 */
class WordPressPublishSeeder extends AreaSeeder
{
    public function run(): void
    {
        foreach (Server::all() as $server) {
            if ($server->hasAgentFeature(WordPress::FEATURE)) {
                $server->update(['agent_features' => [...$server->agent_features, WordPressPublish::FEATURE]]);
            }
        }
    }
}
