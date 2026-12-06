<?php

namespace Database\Seeders\Demo;

use App\Models\ServerGroup;
use App\Services\Placement;

/**
 * Server groups (docs/server-groups.md). The European servers are in the group "Europe". The
 * group "United States" waits for its first server, and only the plans with it can use its
 * servers. web-3 has an old agent and is degraded, so it gets no new websites.
 */
class ServerGroupSeeder extends AreaSeeder
{
    public function run(): void
    {
        $europe = ServerGroup::create([
            'name' => 'Europe',
            'description' => 'The shared servers in London, Amsterdam and Frankfurt.',
            'placement' => Placement::FEWEST_WEBSITES,
        ]);
        ServerGroup::create([
            'name' => 'United States',
            'description' => 'The servers for the customers in the United States.',
            'placement' => Placement::LEAST_LOAD,
            'reserved' => true,
        ]);
        foreach (['web-1', 'web-2', 'web-3'] as $name) {
            $this->server($name)->update(['server_group_id' => $europe->id]);
        }
        $this->server('web-3')->update(['accepts_websites' => false]);
    }
}
