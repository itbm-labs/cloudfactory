<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Validation\Input;
use App\Validation\InputRules;

/**
 * The page cache of a website in the edge proxy (docs/edge.md#page-cache). The edge proxy keeps
 * the pages that the website gives to visitors who did not sign in, in the memory of the server,
 * and gives them again with no request to the website. It does not keep a page for a visitor
 * with a sign-in, cart or comment cookie, a request that is not GET or HEAD, a file, or an
 * answer with a cookie.
 *
 * The panel keeps the value in the column "edge" of the website, with the maintenance mode
 * (WebsiteEdge). The agent gets the value only when the page cache is on, the plan of the website
 * permits it, and the website has domains and is not for panel users only.
 *
 * A purge removes the pages of the website from the cache. The panel starts one after each job
 * that changes the files or the database of the website (jobFinished). The must-use plugin that
 * the agent writes in a WordPress site starts one when the content changes.
 */
final class WebsiteCache
{
    /** The time of a new page cache: 10 minutes. */
    public const DEFAULT_TTL = 600;

    /** The jobs that change the files or the database of a website. A purge follows each of them. */
    private const CHANGES = [
        AgentAction::ActivateRelease,
        AgentAction::Deploy,
        AgentAction::ExtractArchive,
        AgentAction::ImportDatabase,
        AgentAction::ImportFiles,
        AgentAction::InstallWordPress,
        AgentAction::PublishStagingCopy,
        AgentAction::Restore,
        AgentAction::RestoreWordPress,
        AgentAction::RunWpCli,
        AgentAction::UpdateWordPress,
    ];

    /**
     * The stored value of a website, with all keys.
     *
     * @return array{enabled: bool, ttlSeconds: int, exclude: list<string>}
     */
    public static function of(Website $website): array
    {
        $c = is_array($website->edge['cache'] ?? null) ? $website->edge['cache'] : [];

        return [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'ttlSeconds' => (int) ($c['ttlSeconds'] ?? self::DEFAULT_TTL),
            'exclude' => array_values($c['exclude'] ?? []),
        ];
    }

    /** True when the plans of the website and of its reseller permit a page cache. */
    public static function planAllows(Website $website): bool
    {
        return PlanFeatures::allows($website, 'page_cache');
    }

    /** True when the edge proxy keeps the pages of the website. A panel-only website has no page cache. */
    public static function active(Website $website): bool
    {
        return self::of($website)['enabled'] && $website->isPublic() && self::planAllows($website) && ! WebsiteAccess::on($website);
    }

    /**
     * The value for the agent (WebsiteCache in edge.proto), or null for no page cache.
     *
     * @return array{ttlSeconds: int, exclude: list<string>}|null
     */
    public static function forAgent(Website $website): ?array
    {
        if (! self::active($website)) {
            return null;
        }
        $c = self::of($website);

        return ['ttlSeconds' => $c['ttlSeconds'], 'exclude' => $c['exclude']];
    }

    /** The validation rules of a change of the page cache (CacheController::update). */
    public static function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'ttlSeconds' => ['sometimes', 'integer', 'between:'.InputRules::MIN_LOW_CACHE_TTL.','.InputRules::MAX_CACHE_TTL],
            'exclude' => ['sometimes', 'array', 'max:'.InputRules::MAX_CACHE_EXCLUDE_PATHS],
            'exclude.*' => ['string', Input::rule('securityPath')],
        ];
    }

    /**
     * The new stored value after a change. A part that the change does not have keeps its value.
     *
     * @param  array<string, mixed>  $data  The checked request (rules()).
     * @return array{enabled: bool, ttlSeconds: int, exclude: list<string>}
     */
    public static function change(Website $website, array $data): array
    {
        $c = self::of($website);
        if (array_key_exists('enabled', $data)) {
            $c['enabled'] = (bool) $data['enabled'];
        }
        if (array_key_exists('ttlSeconds', $data)) {
            $c['ttlSeconds'] = (int) $data['ttlSeconds'];
        }
        if (array_key_exists('exclude', $data)) {
            $c['exclude'] = array_values(array_unique(array_map('strval', $data['exclude'])));
        }

        return $c;
    }

    /** Refuses a page cache that the plans of the website and of its reseller do not permit. */
    public static function requirePlan(Website $website): void
    {
        PlanFeatures::requireFor($website, 'page_cache');
    }

    /** Starts a purge of the page cache of a website. */
    public static function purge(Website $website, JobDispatcher $jobs): AgentJob
    {
        return $jobs->dispatch($website->server, AgentAction::PurgeWebsiteCache, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
        ], 'Purge the page cache', $website);
    }

    /**
     * A job that changed the files or the database of a website is complete: the panel purges
     * the page cache, so that the visitors see the change at once. A job that failed changes
     * nothing that the visitors see. A publish of a staging copy is the exception: visitors can
     * see the copy before the agent puts back the restore point.
     */
    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        if (! $job->website_id || ! in_array($job->action, self::CHANGES, true)) {
            return;
        }
        if (! $succeeded && ! ($job->action === AgentAction::PublishStagingCopy && WordPressPublish::changedLive($job))) {
            return;
        }
        $website = Website::with(['plan', 'server'])->find($job->website_id);
        if ($website && self::active($website)) {
            self::purge($website, app(JobDispatcher::class));
        }
    }
}
