<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Website;
use Carbon\CarbonImmutable;

/**
 * The visitor statistics of the websites (docs/visitor-statistics.md). The agent of the server of
 * a website counts the requests of the edge proxy while the statistics are on. It keeps one file
 * for each day in UTC, for 400 days. The panel keeps only the switch (websites.visitor_stats).
 */
class VisitorStats
{
    /** The days of a request with no range: the last 30 days. */
    public const DEFAULT_DAYS = 30;

    /** The largest range, and the number of days that the agent keeps. */
    public const MAX_DAYS = 400;

    /** The time limit of a read, in seconds. */
    public const READ_TIMEOUT = 15;

    /** The totals of each day. */
    private const DAY_FIELDS = ['requests', 'pageViews', 'visitors', 'bytes', 'botRequests'];

    /** The lists of the answer. The agent gives each list with the same name. */
    private const LISTS = ['pages', 'referrers', 'countries', 'browsers', 'bots', 'statusCodes'];

    /**
     * The attribution that the license of each country database asks for, by the start of the
     * type of the database.
     */
    private const ATTRIBUTIONS = [
        'DBIP' => ['text' => 'IP geolocation by DB-IP', 'url' => 'https://db-ip.com', 'license' => 'CC BY 4.0'],
        'GeoLite2' => ['text' => 'This product includes GeoLite2 data created by MaxMind', 'url' => 'https://www.maxmind.com', 'license' => 'GeoLite2 End User License Agreement'],
    ];

    public function __construct(private JobDispatcher $jobs, private AgentClient $agent) {}

    /** Turns the statistics of a website on or off in the agent of its server. */
    public function dispatch(Website $website, bool $enabled): AgentJob
    {
        return $this->jobs->dispatch($website->server, AgentAction::SetVisitorStats, [
            'websiteId' => $website->id,
            'enabled' => $enabled,
        ], ($enabled ? 'Turn on' : 'Turn off')." the visitor statistics of {$website->name}", $website);
    }

    /** The panel changes the switch when the agent completed the job. */
    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        if ($job->action !== AgentAction::SetVisitorStats || ! $succeeded || $job->website_id === null) {
            return;
        }
        Website::whereKey($job->website_id)->update(['visitor_stats' => (bool) ($job->payload['enabled'] ?? false)]);
    }

    /**
     * The new server of a website that moved counts its visitors from now. The days of the old
     * server stay there, and the agent removes them with the old copy of the website.
     */
    public function websiteMoved(Website $website): void
    {
        if ($website->visitor_stats) {
            $this->dispatch($website, true);
        }
    }

    /**
     * The statistics of a website for a range of days, from the agent of its server.
     *
     * @return array<string, mixed>
     *
     * @throws AgentCallException
     */
    public function read(Website $website, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $result = $this->agent->call($website->server, 'GetVisitorStats', [
            'websiteId' => $website->id,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ], self::READ_TIMEOUT);

        return self::answer($from, $to, $result);
    }

    /**
     * The answer of the API: each day of the range (zeros for a day with no data), the totals
     * and the lists. The agent gives each 64-bit number as text.
     *
     * @param  array<string, mixed>  $result  The answer of the agent.
     * @return array<string, mixed>
     */
    public static function answer(CarbonImmutable $from, CarbonImmutable $to, array $result): array
    {
        $byDate = [];
        foreach ((array) ($result['days'] ?? []) as $day) {
            $byDate[(string) ($day['date'] ?? '')] = array_map(fn (string $f) => max(0, (int) ($day[$f] ?? 0)), array_combine(self::DAY_FIELDS, self::DAY_FIELDS));
        }
        $zero = array_fill_keys(self::DAY_FIELDS, 0);
        $days = [];
        $totals = $zero;
        for ($d = $from; $d <= $to; $d = $d->addDay()) {
            $values = $byDate[$d->toDateString()] ?? $zero;
            $days[] = ['date' => $d->toDateString(), ...$values];
            foreach (self::DAY_FIELDS as $f) {
                $totals[$f] += $values[$f];
            }
        }
        $lists = [];
        foreach (self::LISTS as $list) {
            $lists[$list] = self::counts($result[$list] ?? []);
        }
        $errors = fn (int $first) => array_sum(array_map(fn (array $c) => (int) $c['name'] >= $first && (int) $c['name'] < $first + 100 ? $c['count'] : 0, $lists['statusCodes']));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'totals' => [...$totals, 'clientErrors' => $errors(400), 'serverErrors' => $errors(500)],
            ...$lists,
            'countryAttribution' => self::attribution((string) ($result['countryDatabase'] ?? '')),
            'countryDatabase' => (string) ($result['countryDatabase'] ?? '') !== '',
        ];
    }

    /**
     * The answer for a website with statistics off: no days and no lists.
     *
     * @return array<string, mixed>
     */
    public static function empty(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => [],
            'totals' => [...array_fill_keys(self::DAY_FIELDS, 0), 'clientErrors' => 0, 'serverErrors' => 0],
            ...array_fill_keys(self::LISTS, []),
            'countryAttribution' => null,
            'countryDatabase' => false,
        ];
    }

    /**
     * A list of the agent: a name and a count in each item. The panel keeps only these fields.
     *
     * @return list<array{name: string, count: int}>
     */
    private static function counts(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $name = (string) ($item['name'] ?? '');
            if ($name !== '') {
                $out[] = ['name' => $name, 'count' => max(0, (int) ($item['count'] ?? 0))];
            }
        }

        return $out;
    }

    /**
     * The attribution of the country database of the agent, or null when the agent has no
     * database, or a database with no known license.
     *
     * @return array{text: string, url: string, license: string}|null
     */
    public static function attribution(string $database): ?array
    {
        foreach (self::ATTRIBUTIONS as $prefix => $attribution) {
            if (str_starts_with($database, $prefix)) {
                return $attribution;
            }
        }

        return null;
    }
}
