<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\Registry\CosignVerifier;
use App\Services\Registry\RegistryClient;
use Throwable;

/**
 * G20: finds a new release of Cloudfactory for the panel.
 *
 * Each release pushes the image "panel-api" with the version as its tag, and signs it with the
 * release key. The panel reads the tags in the registry of the installation (CF_REGISTRY), and
 * takes the newest version that is newer than its own version and that has a good signature.
 * It does not use the API of GitHub, so a mirror of the registry also works (FR-1813). The agent
 * checks the signatures again before it changes the panel (App\Services\PanelUpdates).
 *
 * The panel keeps the result in the setting "panel_release". The scheduler runs the check each
 * day (cloudfactory:check-release).
 */
class ReleaseChecker
{
    /** The setting with the result of the last check. */
    public const SETTING = 'panel_release';

    /** The image that the check reads. */
    public const IMAGE = 'panel-api';

    public function __construct(private RegistryClient $registry, private CosignVerifier $verifier) {}

    public static function make(): self
    {
        return new self(new RegistryClient, CosignVerifier::fromConfig());
    }

    /** The version of the panel that operates now, for example "0.4.0". */
    public static function current(): string
    {
        return ltrim((string) config('cloudfactory.agent.latest_version'), 'v');
    }

    /** The reference of the image of the check, for example "ghcr.io/itbm-labs/panel-api". */
    public static function reference(): string
    {
        return rtrim((string) config('cloudfactory.registry'), '/').'/'.self::IMAGE;
    }

    /**
     * The result of the last check: the newest release that is newer than the panel, the time
     * of the check and its error.
     *
     * @return array{version: ?string, checkedAt: ?string, error: ?string}
     */
    public static function last(): array
    {
        $value = Setting::get(self::SETTING, []);
        $version = is_string($value['version'] ?? null) ? $value['version'] : null;
        // An update or an installation of a newer version makes the old result out of date.
        if ($version !== null && ! self::newer($version, self::current())) {
            $version = null;
        }

        return [
            'version' => $version,
            'checkedAt' => is_string($value['checkedAt'] ?? null) ? $value['checkedAt'] : null,
            'error' => is_string($value['error'] ?? null) ? $value['error'] : null,
        ];
    }

    /** Checks the registry now, keeps the result, and gives it. */
    public function check(): array
    {
        try {
            $version = $this->newest();
            $error = null;
        } catch (Throwable $e) {
            // A failed check keeps the version of the last good check: the release is still there.
            $version = self::last()['version'];
            $error = mb_substr($e->getMessage(), 0, 250);
        }
        Setting::put(self::SETTING, ['version' => $version, 'checkedAt' => now()->toIso8601String(), 'error' => $error]);

        return self::last();
    }

    /** The newest signed release that is newer than the panel, or null. */
    private function newest(): ?string
    {
        if (! $this->verifier->hasKey()) {
            throw new \RuntimeException('The release public key is not installed, so the panel cannot verify new releases.');
        }
        $current = self::current();
        if (self::parse($current) === null) {
            throw new \RuntimeException("The version of the panel ({$current}) is not a release version.");
        }
        $reference = self::reference();
        $candidates = array_values(array_filter($this->registry->tags($reference), fn (string $tag) => self::newer($tag, $current)));
        usort($candidates, fn (string $a, string $b) => self::parse($b) <=> self::parse($a));

        // Take the newest tag with a good signature. Stop after five tags.
        foreach (array_slice($candidates, 0, 5) as $tag) {
            $digest = $this->registry->digest($reference, $tag);
            if ($digest === null) {
                continue;
            }
            if (! $this->verifier->verifies($this->registry->signatures($reference, $digest), $reference, $digest)) {
                Audit::system('Refused release without a good signature', "{$reference}:{$tag}");

                continue;
            }

            return ltrim($tag, 'v');
        }

        return null;
    }

    /**
     * Parses a release version "1.2.3". A rebuild ("1.2.3-r4") or a test version
     * ("1.2.3-rc.1") is not a release of the panel.
     *
     * @return array{int, int, int}|null
     */
    public static function parse(string $version): ?array
    {
        if (! preg_match('/^v?(\d{1,6})\.(\d{1,6})\.(\d{1,6})$/', $version, $m)) {
            return null;
        }

        return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }

    /** True when $version is a release that is newer than $than. */
    public static function newer(string $version, string $than): bool
    {
        $a = self::parse($version);
        $b = self::parse($than);

        return $a !== null && $b !== null && $a > $b;
    }
}
