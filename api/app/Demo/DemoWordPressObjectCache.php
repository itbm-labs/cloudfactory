<?php

namespace App\Demo;

use App\Models\AgentJob;
use App\Models\WordPressSite;

/**
 * The object cache of WordPress in the demonstration agent (SetWordPressObjectCache). The agent
 * has no WordPress and no Valkey. To turn the object cache on, it gives the Valkey database a
 * free number, and installs and activates the plugin Redis Object Cache. To turn it off, it
 * deactivates the plugin.
 */
final class DemoWordPressObjectCache
{
    private const PLUGIN = 'redis-cache';

    /** @return array<string, mixed> */
    public static function result(AgentJob $job): array
    {
        $site = WordPressSite::where('website_id', $job->website_id)->first();
        if (! $site) {
            return [];
        }
        $on = (bool) ($job->payload['on'] ?? false);
        $inventory = DemoWordPress::inventoryOf($site);
        $plugins = array_values(array_filter($inventory['plugins'], fn ($p) => ($p['name'] ?? '') !== self::PLUGIN));
        $old = collect($inventory['plugins'])->firstWhere('name', self::PLUGIN);
        if ($on || $old) {
            $plugins[] = ['name' => self::PLUGIN, 'title' => 'Redis Object Cache', 'status' => $on ? 'active' : 'inactive', 'version' => $old['version'] ?? '3.0.2', 'update' => $old['update'] ?? null];
            usort($plugins, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
        }
        $inventory['plugins'] = $plugins;

        return ['wordpress' => $inventory] + ($on ? ['number' => RunDemoJob::freeValkeyNumber($job)] : []);
    }
}
