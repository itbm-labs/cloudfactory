<?php

namespace App\Demo;

use App\Models\AgentJob;
use App\Models\WordPressSite;
use Illuminate\Support\Str;

/**
 * The WordPress tools of the demonstration agent (ConfigureWordPress). The agent has no
 * WordPress, so it applies the WP-CLI commands of the panel to the versions that the panel
 * knows: a plugin that it installs gets version 1.0.0.
 */
final class DemoWordPressTools
{
    /** The names of some plugins and themes from WordPress.org. */
    private const TITLES = [
        'classic-editor' => 'Classic Editor',
        'contact-form-7' => 'Contact Form 7',
        'redis-cache' => 'Redis Object Cache',
        'woocommerce' => 'WooCommerce',
        'wordfence' => 'Wordfence Security',
        'wordpress-seo' => 'Yoast SEO',
    ];

    /** @return array<string, mixed> */
    public static function result(AgentJob $job): array
    {
        $site = WordPressSite::where('website_id', $job->website_id)->first();
        $inventory = $site ? DemoWordPress::inventoryOf($site) : [];
        $output = [];
        foreach ((array) ($job->payload['steps'] ?? []) as $step) {
            $args = array_values(array_filter((array) ($step['args'] ?? []), 'is_string'));
            [$inventory, $line] = self::apply($inventory, $args);
            $output[] = '$ wp '.implode(' ', array_slice(array_values(array_filter($args, fn ($a) => ! str_starts_with($a, '-'))), 0, 2))."\n".$line;
        }
        $result = ['output' => implode("\n", $output), 'failed' => []];
        if (! ($job->payload['noCheck'] ?? false) && $inventory !== []) {
            $result['wordpress'] = $inventory;
        }

        return $result;
    }

    /**
     * One command: the new versions and the output.
     *
     * @param  array<string, mixed>  $inventory
     * @param  list<string>  $args
     * @return array{0: array<string, mixed>, 1: string}
     */
    private static function apply(array $inventory, array $args): array
    {
        $words = array_values(array_filter($args, fn ($a) => ! str_starts_with($a, '-')));
        [$kind, $command, $name] = array_pad($words, 3, '');
        $list = $kind.'s';
        $items = (array) ($inventory[$list] ?? []);
        switch ("{$kind} {$command}") {
            case 'plugin install':
            case 'theme install':
                $slug = str_starts_with($name, 'https://') ? Str::before(basename((string) parse_url($name, PHP_URL_PATH)), '.') : $name;
                $active = in_array('--activate', $args, true);
                if ($active && $kind === 'theme') {
                    $items = self::deactivateThemes($items);
                }
                $items[] = ['name' => $slug, 'title' => self::TITLES[$slug] ?? Str::headline($slug), 'status' => $active ? 'active' : 'inactive', 'version' => '1.0.0', 'update' => null];
                $inventory[$list] = $items;

                return [$inventory, ucfirst($kind)." installed successfully.\n".($active ? "Success: Installed and activated 1 of 1 {$list}." : "Success: Installed 1 of 1 {$list}.")];
            case 'plugin activate':
            case 'theme activate':
                if ($kind === 'theme') {
                    $items = self::deactivateThemes($items);
                }
                $inventory[$list] = self::withStatus($items, $name, 'active');

                return [$inventory, $kind === 'theme' ? "Success: Switched to '".self::title($items, $name)."' theme." : "Plugin '{$name}' activated.\nSuccess: Activated 1 of 1 plugins."];
            case 'plugin deactivate':
                if (self::status($items, $name) !== 'active') {
                    return [$inventory, "Warning: Plugin '{$name}' isn't active.\nSuccess: Plugin already deactivated."];
                }
                $inventory[$list] = self::withStatus($items, $name, 'inactive');

                return [$inventory, "Plugin '{$name}' deactivated.\nSuccess: Deactivated 1 of 1 plugins."];
            case 'plugin uninstall':
            case 'theme delete':
                $inventory[$list] = array_values(array_filter($items, fn ($i) => ($i['name'] ?? null) !== $name));

                return [$inventory, $kind === 'theme' ? "Deleted '{$name}' theme.\nSuccess: Deleted 1 of 1 themes." : "Uninstalled and deleted '{$name}' plugin.\nSuccess: Uninstalled 1 of 1 plugins."];
            case 'config set':
                if ($name === 'WP_DEBUG') {
                    $inventory['debug'] = ($words[3] ?? '') === 'true';
                }

                return [$inventory, "Success: Updated the constant '{$name}' in the 'wp-config.php' file with the raw value '".($words[3] ?? '')."'."];
            case 'user update':
                return [$inventory, "Success: Updated user {$name}."];
        }

        return [$inventory, 'Success: The demonstration agent ran the command.'];
    }

    /**
     * A new site with the theme of its plan: the theme is active (WordPressDefaults).
     *
     * @param  array<string, mixed>  $inventory
     * @return array<string, mixed>
     */
    public static function withTheme(array $inventory, mixed $theme): array
    {
        if (! is_string($theme) || $theme === '') {
            return $inventory;
        }
        $themes = self::deactivateThemes(array_values(array_filter((array) ($inventory['themes'] ?? []), fn ($t) => ($t['name'] ?? null) !== $theme)));
        $themes[] = ['name' => $theme, 'title' => Str::headline($theme), 'status' => 'active', 'version' => '1.0.0'];

        return ['themes' => $themes] + $inventory;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function withStatus(array $items, string $name, string $status): array
    {
        return array_map(fn ($i) => ($i['name'] ?? null) === $name ? ['status' => $status] + $i : $i, $items);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function deactivateThemes(array $items): array
    {
        return array_map(fn ($i) => in_array($i['status'] ?? '', ['active', 'parent'], true) ? ['status' => 'inactive'] + $i : $i, $items);
    }

    /** @param list<array<string, mixed>> $items */
    private static function status(array $items, string $name): ?string
    {
        foreach ($items as $i) {
            if (($i['name'] ?? null) === $name) {
                return (string) ($i['status'] ?? '');
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $items */
    private static function title(array $items, string $name): string
    {
        foreach ($items as $i) {
            if (($i['name'] ?? null) === $name) {
                return (string) ($i['title'] ?? $name);
            }
        }

        return $name;
    }
}
