<?php

namespace App\Demo;

use App\Models\Website;
use App\Services\AgentCallException;
use Carbon\CarbonImmutable;

/**
 * The visitor statistics of the demonstration agent (docs/visitor-statistics.md). The sample
 * websites with statistics on have plausible days with a weekly pattern, from a fixed start. The
 * values come from the name of the website and the day, so each answer is the same each time. A
 * website that the user turns on in the demonstration has no days yet.
 */
final class DemoVisitorStats
{
    /** The methods of the agent that this class answers. */
    public const METHODS = ['GetVisitorStats'];

    /**
     * The sample websites with statistics: the days since the start, the page views of a usual
     * weekday, and the pages with their shares.
     */
    private const SITES = [
        'acme.example.com' => [200, 620, [
            '/' => 0.31, '/services/' => 0.12, '/blog/' => 0.09, '/about/' => 0.08, '/contact/' => 0.07, '/blog/our-new-office/' => 0.06,
            '/case-studies/' => 0.05, '/careers/' => 0.04, '/blog/five-tips-for-a-faster-website/' => 0.03, '/privacy-policy/' => 0.01,
        ]],
        'shop.acme.example.com' => [75, 1450, [
            '/' => 0.24, '/shop/' => 0.15, '/product/espresso-grinder/' => 0.09, '/product-category/coffee/' => 0.08, '/cart/' => 0.07,
            '/product/pour-over-kettle/' => 0.06, '/checkout/' => 0.05, '/my-account/' => 0.04, '/blog/how-to-dial-in-espresso/' => 0.04,
            '/product/house-blend-1kg/' => 0.03, '/about/' => 0.02, '/contact/' => 0.015, '/shipping/' => 0.01,
        ]],
    ];

    private const REFERRERS = [
        'google.com' => 0.19, 'news.ycombinator.com' => 0.04, 'duckduckgo.com' => 0.03, 'bing.com' => 0.025, 'reddit.com' => 0.012,
        't.co' => 0.01, 'github.com' => 0.006, 'linkedin.com' => 0.005, 'facebook.com' => 0.004,
    ];

    private const COUNTRIES = [
        'GB' => 0.33, 'US' => 0.21, 'DE' => 0.1, 'FR' => 0.07, 'NL' => 0.05, 'IE' => 0.04, 'CA' => 0.03, 'AU' => 0.03, 'ES' => 0.025,
        'IN' => 0.02, 'SE' => 0.015, 'PL' => 0.012, 'JP' => 0.01, 'unknown' => 0.008,
    ];

    private const BROWSERS = ['Chrome' => 0.52, 'Safari' => 0.25, 'Edge' => 0.09, 'Firefox' => 0.07, 'Samsung Internet' => 0.04, 'Opera' => 0.01, 'Other' => 0.02];

    private const BOTS = [
        'Googlebot' => 0.31, 'Bingbot' => 0.16, 'AhrefsBot' => 0.12, 'GPTBot' => 0.08, 'SemrushBot' => 0.07, 'Cloudfactory' => 0.06,
        'ClaudeBot' => 0.05, 'YandexBot' => 0.03, 'curl' => 0.03, 'python-requests' => 0.02, 'No user agent' => 0.01,
    ];

    /** The share of the requests of each status code. */
    private const STATUS = ['200' => 0.862, '206' => 0.004, '301' => 0.024, '302' => 0.008, '304' => 0.068, '403' => 0.003, '404' => 0.028, '429' => 0.001, '500' => 0.0015, '502' => 0.0005];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function call(string $method, array $payload): array
    {
        $website = Website::find((string) ($payload['websiteId'] ?? '')) ?? throw new AgentCallException('invalid_argument', 'the agent does not know this website');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($payload['from'] ?? ''), 'UTC');
        $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($payload['to'] ?? ''), 'UTC');
        if (! $from || ! $to || $from > $to) {
            throw new AgentCallException('invalid_argument', 'the range of days is not valid');
        }
        $answer = ['enabled' => (bool) $website->visitor_stats, 'countryDatabase' => 'DBIP-Country-Lite'];
        $site = self::SITES[$website->name] ?? null;
        if ($site === null || ! $website->visitor_stats) {
            return $answer;
        }
        [$since, $base, $pages] = $site;
        $now = CarbonImmutable::now('UTC');
        $start = $now->startOfDay()->subDays($since);
        $days = [];
        $sum = ['pageViews' => 0, 'requests' => 0, 'botRequests' => 0];
        for ($d = max($from, $start); $d <= $to && $d <= $now; $d = $d->addDay()) {
            // A weekly pattern, a small growth, and a variation of each day. Today is not complete.
            $weekday = [0.62, 1.0, 1.08, 1.05, 1.02, 0.94, 0.7][$d->dayOfWeek];
            $growth = 1 + 0.25 * (1 - $now->diffInDays($d, true) / max(1, $since));
            $noise = 0.85 + (crc32($website->name.$d->toDateString()) % 300) / 1000;
            $part = $d->isSameDay($now) ? ($now->hour * 60 + $now->minute) / 1440 : 1;
            $views = (int) round($base * $weekday * $growth * $noise * $part);
            $bots = (int) round($views * 0.36);
            $requests = (int) round($views * 4.2) + $bots;
            $days[] = [
                'date' => $d->toDateString(),
                'requests' => (string) $requests,
                'pageViews' => (string) $views,
                'visitors' => (string) (int) round($views / 2.7),
                'bytes' => (string) ($requests * 41_300),
                'botRequests' => (string) $bots,
            ];
            $sum['pageViews'] += $views;
            $sum['requests'] += $requests;
            $sum['botRequests'] += $bots;
        }
        if ($days === []) {
            return $answer;
        }

        return $answer + [
            'days' => $days,
            'pages' => self::share($pages, $sum['pageViews']),
            'referrers' => self::share(self::REFERRERS, $sum['pageViews']),
            'countries' => self::share(self::COUNTRIES, $sum['pageViews']),
            'browsers' => self::share(self::BROWSERS, $sum['pageViews']),
            'bots' => self::share(self::BOTS, $sum['botRequests']),
            'statusCodes' => self::share(self::STATUS, $sum['requests'], sorted: false),
        ];
    }

    /**
     * A list with the share of each name of a total, the largest first, as the agent gives it.
     *
     * @param  array<string, float>  $shares
     * @return list<array{name: string, count: string}>
     */
    private static function share(array $shares, int $total, bool $sorted = true): array
    {
        $out = [];
        foreach ($shares as $name => $share) {
            $count = (int) round($total * $share);
            if ($count > 0) {
                $out[] = ['name' => (string) $name, 'count' => $count];
            }
        }
        if ($sorted) {
            usort($out, fn (array $a, array $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);
        }

        return array_map(fn (array $c) => ['name' => $c['name'], 'count' => (string) $c['count']], $out);
    }
}
