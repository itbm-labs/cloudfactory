<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Plans\PlanFeatures;
use App\Services\AgentCallException;
use App\Services\Audit;
use App\Services\VisitorStats;
use App\Services\WebsiteTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The visitor statistics of a website (docs/visitor-statistics.md): page views, unique visitors,
 * pages, referrers, countries, browsers, robots and status codes, for each day in UTC. The agent
 * of the server of the website keeps the days. The statistics are off by default.
 */
class VisitorStatsController extends Controller
{
    use Concerns;

    public function __construct(private VisitorStats $stats) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $day = fn (string $date) => CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
        $to = isset($data['to']) ? $day($data['to']) : CarbonImmutable::now('UTC')->startOfDay();
        $from = isset($data['from']) ? $day($data['from']) : $to->subDays(VisitorStats::DEFAULT_DAYS - 1);
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The first day must not be after the last day.']);
        }
        if ($from->diffInDays($to) + 1 > VisitorStats::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'A range can have at most '.VisitorStats::MAX_DAYS.' days.']);
        }
        $answer = VisitorStats::empty($from, $to);
        // Statistics that are off have no days: the panel does not ask the agent.
        if ($website->visitor_stats && $website->server !== null) {
            try {
                $answer = $this->stats->read($website, $from, $to);
            } catch (AgentCallException $e) {
                abort($e->status(), $e->userMessage());
            }
        }

        return response()->json([
            'enabled' => (bool) $website->visitor_stats,
            // False when a plan of the website or of its reseller does not include statistics.
            'allowed' => PlanFeatures::allows($website, 'visitor_stats'),
            ...$answer,
        ]);
    }

    /** Turns the statistics on or off. Off deletes the days on the server. */
    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = (bool) $data['enabled'];
        abort_if($website->server === null, 409, 'This website has no server.');
        if ($enabled) {
            WebsiteController::refuseFailed($website);
            abort_if(! $website->isPublic(), 409, 'Only a website with domains gets requests from the internet, so only such a website can have visitor statistics.');
            abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you turn on the visitor statistics.');
            PlanFeatures::requireFor($website, 'visitor_stats');
        }
        $job = DB::transaction(function () use ($website, $enabled) {
            // The checks used the plans of the customer of the website. A transfer of the website
            // can give it a different customer at the same time (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website, 'enabled');

            return $this->stats->dispatch($website, $enabled);
        });
        Audit::record($request, $enabled ? 'Turned on visitor statistics' : 'Turned off visitor statistics', $website->name, $website->customer_id);

        return response()->json(['enabled' => (bool) $website->visitor_stats, 'job' => new JobResource($job)], 202);
    }
}
