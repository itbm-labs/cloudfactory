<?php

namespace Tests\Feature;

use App\Services\Packs\PackManifest;
use Tests\TestCase;

/**
 * The app packs of Cloudfactory (docs/packs.md#the-packs-of-cloudfactory) are the files
 * plugins/packs/SLUG/pack.json with the publisher Cloudfactory and the kind app. An
 * administrator installs them with no change, so the panel must read each one, and a new panel
 * must be able to install each app.
 */
class AppPacksOfCloudfactoryTest extends TestCase
{
    /** The PHP versions of a new panel (InstallPanel). */
    private const PHP = ['8.4', '8.5'];

    /** The PHP extensions of the plans of a new panel (InstallPanel). */
    private const EXTENSIONS = ['opcache', 'intl', 'gd', 'zip', 'exif', 'bcmath', 'mysqli', 'pdo_mysql', 'pdo_pgsql', 'redis', 'imagick', 'soap'];

    public function test_the_panel_reads_each_app_pack_of_cloudfactory(): void
    {
        $found = 0;
        foreach (glob(base_path('../plugins/packs/*/pack.json')) ?: [] as $path) {
            $m = PackManifest::parse((string) file_get_contents($path));
            if ($m['publisher'] !== 'Cloudfactory' || $m['kind'] !== PackManifest::KIND_APP) {
                continue;
            }
            $found++;
            $app = $m['app'];
            $this->assertSame(basename(dirname($path)), $m['slug'], $path);
            $this->assertSame([], $m['images'], $path);
            foreach ($app['runtimes'] as $runtime) {
                if (in_array($runtime['runtime'], ['frankenphp', 'apache-php-fpm'], true)) {
                    $this->assertNotSame([], array_intersect($runtime['versions'], self::PHP), "{$path}: a new panel has none of the PHP versions of {$runtime['runtime']}.");
                }
            }
            $this->assertSame([], array_values(array_diff($app['phpExtensions'], self::EXTENSIONS)), "{$path}: the plans of a new panel do not have each PHP extension.");
        }
        $this->assertGreaterThan(0, $found, 'plugins/packs has no app pack of Cloudfactory.');
    }
}
