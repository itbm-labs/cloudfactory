<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Website;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * The settings of a website in the edge proxy that are not its protection (docs/edge.md):
 *
 * - the maintenance mode: the edge proxy gives the maintenance page with the status 503 to each
 *   visitor, and lets the allowed IP addresses see the website;
 * - the page cache (WebsiteCache);
 * - the panel-only mode (WebsiteAccess);
 * - the static copy of a WordPress site (WebsiteStatic).
 *
 * The panel keeps the value in the column "edge" of the website, and adds it to each job with
 * the website (AgentClient), with the pages that the panel makes with the brand of the customer
 * (EdgePages): the maintenance page, the page of a stopped website and the page of a bandwidth
 * block.
 */
final class WebsiteEdge
{
    /**
     * The stored value of a website, with all keys.
     *
     * @return array{maintenance: array{enabled: bool, allow: list<string>, message: ?string, since: ?string}, cache: array{enabled: bool, ttlSeconds: int, exclude: list<string>}, access: array{panelOnly: bool, key: ?string}, static: array{serving: bool, publishedAt: ?string, files: ?int}}
     */
    public static function of(Website $website): array
    {
        $m = is_array($website->edge['maintenance'] ?? null) ? $website->edge['maintenance'] : [];

        return [
            'maintenance' => [
                'enabled' => (bool) ($m['enabled'] ?? false),
                'allow' => array_values($m['allow'] ?? []),
                'message' => is_string($m['message'] ?? null) && $m['message'] !== '' ? $m['message'] : null,
                'since' => is_string($m['since'] ?? null) ? $m['since'] : null,
            ],
            'cache' => WebsiteCache::of($website),
            'access' => WebsiteAccess::of($website),
            'static' => WebsiteStatic::of($website),
        ];
    }

    /** True when the website is in maintenance mode. */
    public static function maintenanceOn(Website $website): bool
    {
        return self::of($website)['maintenance']['enabled'];
    }

    /**
     * The maintenance mode for the API.
     *
     * @return array{enabled: bool, allow: list<string>, message: ?string, since: ?string}
     */
    public static function forApi(Website $website): array
    {
        return self::of($website)['maintenance'];
    }

    /**
     * The value for the agent (WebsiteEdge in edge.proto). It always has the page of a stopped
     * website, so that a stop gets the page of the brand. It has the bandwidth page while the
     * website has a bandwidth block (BandwidthBlocks).
     *
     * @return array<string, mixed>
     */
    public static function forAgent(Website $website): array
    {
        $m = self::of($website)['maintenance'];
        $out = ['stoppedPage' => EdgePages::stoppedPage($website)];
        if ($website->bandwidth_blocked) {
            $out['bandwidthPage'] = EdgePages::bandwidthPage($website);
        }
        if ($m['enabled']) {
            $out['maintenance'] = ['allow' => $m['allow'], 'page' => EdgePages::maintenancePage($website)];
        }
        $cache = WebsiteCache::forAgent($website);
        if ($cache !== null) {
            $out['cache'] = $cache;
        }
        $access = WebsiteAccess::forAgent($website);
        if ($access !== null) {
            $out['access'] = $access;
        }

        return $out;
    }

    /**
     * The values that the panel adds to a job, as for the protection: the settings for a change
     * of the settings, for a start or a stop and for a bandwidth block, and the first page of a
     * new website. Thus a job that waited in the queue does not undo a later change.
     *
     * @return array<string, mixed>
     */
    public static function forJob(AgentJob $job): array
    {
        $uses = [AgentAction::CreateWebsite, AgentAction::SetBandwidthBlock, AgentAction::SetWebsiteEdge, AgentAction::SetWebsitePower];
        if (! in_array($job->action, $uses, true) || ! $job->website_id) {
            return [];
        }
        $website = Website::with('customer')->whereKey($job->website_id)->first();
        if (! $website) {
            return [];
        }

        // A new website with an app gets no default page: the agent installs the app in it.
        return $job->action === AgentAction::CreateWebsite
            ? ($website->app()->exists() ? [] : ['defaultPage' => EdgePages::newWebsitePage($website)])
            : ['edge' => self::forAgent($website)];
    }

    /** The validation rules of a change of the maintenance mode (MaintenanceController::update). */
    public static function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'allow' => ['sometimes', 'array', 'max:'.InputRules::MAX_IP_RULES],
            'allow.*' => ['string', 'max:64'],
            'message' => ['sometimes', 'nullable', 'string', Input::rule('edgePageMessage')],
        ];
    }

    /**
     * The new stored value after a change. A part that the change does not have keeps its value.
     *
     * @param  array<string, mixed>  $data  The checked request (rules()).
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function change(Website $website, array $data): array
    {
        $s = self::of($website);
        $m = $s['maintenance'];
        if (array_key_exists('enabled', $data)) {
            $on = (bool) $data['enabled'];
            if ($on !== $m['enabled']) {
                $m['since'] = $on ? now()->toIso8601ZuluString() : null;
            }
            $m['enabled'] = $on;
        }
        if (array_key_exists('allow', $data)) {
            $allow = [];
            foreach ($data['allow'] as $i => $value) {
                $range = WebsiteSecurity::range((string) $value);
                if ($range === null) {
                    throw ValidationException::withMessages(["allow.{$i}" => 'Enter an IP address or a range, for example 203.0.113.10, 203.0.113.0/24 or 2001:db8::/32.']);
                }
                $allow[] = $range;
            }
            $m['allow'] = array_values(array_unique($allow));
        }
        if (array_key_exists('message', $data)) {
            $message = is_string($data['message']) ? trim($data['message']) : '';
            $m['message'] = $message === '' ? null : $message;
        }
        $s['maintenance'] = $m;

        return $s;
    }
}
