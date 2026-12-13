<?php

namespace App\Demo;

use App\Services\ImageScans;

/**
 * The vulnerability scans of the demonstration agent (actions.ScanImage). The result comes from
 * the name and the digest of the image, so that a scan of the same image gives the same result.
 * The vulnerabilities are real, but the demonstration images do not exist.
 */
final class DemoImageScan
{
    /** The vulnerabilities that a demonstration image can have, the most severe first. */
    private const FINDINGS = [
        ['CVE-2024-45491', 'critical', 'libexpat1', '2.5.0-1', 'deb', '2.5.0-1+deb12u1', '/var/lib/dpkg/status', false, 'An integer overflow in the XML parser Expat on 32-bit platforms.'],
        ['CVE-2023-45853', 'critical', 'zlib1g', '1:1.2.13.dfsg-1', 'deb', '', '/var/lib/dpkg/status', false, 'An integer overflow in the MiniZip code of zlib, through a long file name.'],
        ['CVE-2023-4911', 'high', 'libc6', '2.36-9+deb12u1', 'deb', '2.36-9+deb12u3', '/var/lib/dpkg/status', true, 'A buffer overflow in the dynamic loader of the GNU C Library, through GLIBC_TUNABLES.'],
        ['CVE-2023-44487', 'high', 'libnghttp2-14', '1.52.0-1', 'deb', '1.52.0-1+deb12u1', '/var/lib/dpkg/status', true, 'The HTTP/2 protocol permits a denial of service: a fast reset of streams.'],
        ['CVE-2024-21538', 'high', 'cross-spawn', '7.0.3', 'npm', '7.0.5', '/srv/app/node_modules/cross-spawn/package.json', false, 'A regular expression denial of service in cross-spawn.'],
        ['CVE-2024-45590', 'high', 'body-parser', '1.20.2', 'npm', '1.20.3', '/srv/app/node_modules/body-parser/package.json', false, 'A denial of service in body-parser when URL encoding is on.'],
        ['CVE-2024-37890', 'high', 'ws', '8.16.0', 'npm', '8.17.1', '/srv/app/node_modules/ws/package.json', false, 'A request with many HTTP headers can crash a ws server.'],
        ['CVE-2024-28182', 'medium', 'libnghttp2-14', '1.52.0-1', 'deb', '1.52.0-1+deb12u2', '/var/lib/dpkg/status', false, 'Too many CONTINUATION frames make nghttp2 use much CPU.'],
        ['CVE-2024-43796', 'medium', 'express', '4.19.2', 'npm', '4.20.0', '/srv/app/node_modules/express/package.json', false, 'A cross-site scripting risk in res.redirect() of Express.'],
        ['CVE-2024-4741', 'low', 'libssl3', '3.0.11-1~deb12u2', 'deb', '3.0.14-1~deb12u1', '/var/lib/dpkg/status', false, 'A use after free in SSL_free_buffers of OpenSSL.'],
        ['CVE-2022-0563', 'low', 'util-linux', '2.38.1-5+b1', 'deb', '', '/var/lib/dpkg/status', false, 'The commands chfn and chsh can show a part of a file of root.'],
        ['CVE-2011-3374', 'negligible', 'apt', '2.6.1', 'deb', '', '/var/lib/dpkg/status', false, 'apt-key does not check the keys that it downloads correctly.'],
    ];

    /** The demonstration scan of about one image of each five finds no vulnerabilities: the image whose seed gives this number. */
    private const CLEAN = 3;

    /**
     * The result of a scan of an image, as the agent gives it.
     *
     * @return array<string, mixed>
     */
    public static function result(string $image): array
    {
        $seed = crc32($image);
        $findings = [];
        if ($seed % 5 !== self::CLEAN) {
            foreach (self::FINDINGS as $i => [$id, $severity, $package, $version, $type, $fixedIn, $path, $exploited, $title]) {
                // About two of each three vulnerabilities, but always the first one.
                if ($i > 0 && ($seed >> $i) % 3 === 0) {
                    continue;
                }
                $findings[] = [
                    'id' => $id, 'severity' => $severity, 'package' => $package, 'version' => $version, 'type' => $type,
                    'fixedIn' => $fixedIn, 'path' => $path, 'exploited' => $exploited,
                    'url' => 'https://nvd.nist.gov/vuln/detail/'.$id, 'title' => $title,
                ];
            }
        }
        $counts = array_fill_keys(ImageScans::SEVERITIES, 0);
        foreach ($findings as $f) {
            $counts[$f['severity']]++;
        }

        return [
            'image' => $image,
            'distro' => str_starts_with($image, 'localhost/') ? 'debian 12' : 'debian 12.8',
            'scanner' => 'grype 0.104.1',
            'databaseBuilt' => now()->utc()->startOfDay()->addHours(6)->subDay()->toIso8601String(),
            'counts' => $counts,
            'total' => count($findings),
            'fixable' => count(array_filter($findings, fn (array $f) => $f['fixedIn'] !== '')),
            'exploited' => count(array_filter($findings, fn (array $f) => $f['exploited'])),
            'findings' => $findings,
            'truncated' => false,
        ];
    }
}
