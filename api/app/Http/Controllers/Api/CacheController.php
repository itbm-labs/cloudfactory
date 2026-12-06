<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Website;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\WebsiteAccess;
use App\Services\WebsiteCache;
use App\Services\WebsiteEdge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page cache of a website (App\Services\WebsiteCache). The panel saves a change at once, and
 * the agent applies it to the edge route. The container of the website does not restart. A
 * change of the page cache empties the cache of the website.
 */
class CacheController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(self::present($website));
    }

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        $data = $request->validate(WebsiteCache::rules());
        $before = WebsiteEdge::of($website);
        $after = $before;
        $after['cache'] = WebsiteCache::change($website, $data);
        if ($after === $before) {
            return response()->json([...self::present($website), 'job' => null]);
        }
        if ($after['cache']['enabled']) {
            WebsiteCache::requirePlan($website);
        }
        $website->update(['edge' => $after]);
        Audit::record($request, 'Changed page cache', $website->name.': '.self::summary($before['cache'], $after['cache']), $website->customer_id);
        // The panel adds the current value each time that it sends the job (AgentClient).
        $job = $this->jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
        ], $after['cache']['enabled'] ? 'Set page cache' : 'Turn off page cache', $website);

        return response()->json([...self::present($website->refresh()), 'job' => new JobResource($job)], 202);
    }

    /** Removes the pages of the website from the page cache. */
    public function purge(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        abort_unless(WebsiteCache::active($website), 409, 'The page cache of this website is off.');
        Audit::record($request, 'Purged page cache', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource(WebsiteCache::purge($website, $this->jobs))], 202);
    }

    /** The website of a change, or an error when the website cannot have a page cache. */
    private function refuseChange(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
        abort_unless($website->isPublic(), 409, 'Only a website with domains has a page cache. A '.Website::KIND_NAMES[$website->kind].' gets no requests from the internet.');

        return $website;
    }

    /** @return array{cache: array{enabled: bool, ttlSeconds: int, exclude: list<string>}, planAllows: bool, panelOnly: bool} */
    private static function present(Website $website): array
    {
        return ['cache' => WebsiteCache::of($website), 'planAllows' => WebsiteCache::planAllows($website), 'panelOnly' => WebsiteAccess::on($website)];
    }

    /**
     * The parts that changed, for the audit log.
     *
     * @param  array{enabled: bool, ttlSeconds: int, exclude: list<string>}  $before
     * @param  array{enabled: bool, ttlSeconds: int, exclude: list<string>}  $after
     */
    private static function summary(array $before, array $after): string
    {
        $parts = [];
        if ($before['enabled'] !== $after['enabled']) {
            $parts[] = $after['enabled'] ? 'on' : 'off';
        }
        if ($before['ttlSeconds'] !== $after['ttlSeconds']) {
            $parts[] = $after['ttlSeconds'].' seconds';
        }
        if ($before['exclude'] !== $after['exclude']) {
            $parts[] = count($after['exclude']).' excluded paths';
        }

        return implode('; ', $parts);
    }
}
