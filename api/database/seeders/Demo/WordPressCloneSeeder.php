<?php

namespace Database\Seeders\Demo;

use App\Models\Server;
use App\Services\WordPress;

/**
 * The clone of a website (docs/clones.md). The agents of the servers with WordPress can clone
 * a WordPress site.
 */
class WordPressCloneSeeder extends AreaSeeder
{
    public function run(): void
    {
        foreach (Server::all() as $server) {
            if ($server->hasAgentFeature(WordPress::FEATURE)) {
                $server->update(['agent_features' => [...$server->agent_features, WordPress::CLONE_FEATURE]]);
            }
        }
    }
}
