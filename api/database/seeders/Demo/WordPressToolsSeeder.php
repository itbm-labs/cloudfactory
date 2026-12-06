<?php

namespace Database\Seeders\Demo;

use App\Models\Plan;
use App\Models\WordPressSite;
use Illuminate\Support\Str;

/**
 * The WordPress tools (docs/wordpress.md): the users of the WordPress sites from the last check,
 * and the debug mode. Corner Bakery has the debug mode on, because the update of Elementor
 * failed. Only the office of Acme opens wp-admin on the website of Acme. The plan Business
 * installs two plugins and a theme in each new WordPress site.
 */
class WordPressToolsSeeder extends AreaSeeder
{
    public function run(): void
    {
        $user = fn (int $id, string $login, string $email, string $name, string $role) => ['id' => $id, 'login' => $login, 'email' => $email, 'displayName' => $name, 'roles' => [$role]];
        $users = [
            'acme.example.com' => [
                $user(1, 'acme-admin', 'web@acme.example.com', 'Acme Web Team', 'administrator'),
                $user(2, 'maria', 'maria@acme.example.com', 'Maria Lopez', 'editor'),
                $user(3, 'tom', 'tom@acme.example.com', 'Tom Becker', 'author'),
                $user(4, 'seo-agency', 'hello@seo-agency.example.net', 'SEO Agency', 'contributor'),
            ],
            'cornerbakery.example.org' => [
                $user(1, 'bakery', 'owner@cornerbakery.example.org', 'Corner Bakery', 'administrator'),
                $user(2, 'sam', 'sam@cornerbakery.example.org', 'Sam Okafor', 'shop_manager'),
            ],
            'northwind.example.com' => [
                $user(1, 'northwind', 'ops@northwind.example.com', 'Northwind Agency', 'administrator'),
            ],
        ];
        foreach (WordPressSite::with('website')->get() as $site) {
            $site->update([
                'users' => $users[$site->website->name] ?? [$user(1, (string) $site->admin_user, 'admin@'.$site->website->name, Str::headline((string) $site->admin_user), 'administrator')],
                'debug' => $site->website->name === 'cornerbakery.example.org',
            ]);
        }
        $acme = $this->website('acme.example.com');
        $acme->update(['security' => [...($acme->security ?? []), 'adminAllow' => ['192.0.2.10', '198.51.100.0/24']]]);
        Plan::where('name', 'Business')->firstOrFail()->update(['wordpress_defaults' => ['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra']]);
    }
}
