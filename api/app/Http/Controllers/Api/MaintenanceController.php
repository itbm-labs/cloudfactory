<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Website;
use App\Services\Audit;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\WebsiteEdge;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The maintenance mode of a website (App\Services\WebsiteEdge). The edge proxy gives the
 * maintenance page with the status 503 to each visitor, and lets the allowed IP addresses see
 * the website. The panel saves a change at once, and the agent applies it to the edge route. The
 * container of the website does not restart.
 */
class MaintenanceController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        // The address of the user, for "Allow my address". The edge proxy compares the address
        // that connects to it.
        return response()->json(['maintenance' => WebsiteEdge::forApi($website), 'yourAddress' => $request->ip()]);
    }

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
        abort_unless($website->isPublic(), 409, 'Only a website with domains has a maintenance mode. A '.Website::KIND_NAMES[$website->kind].' gets no requests from the internet.');
        $data = $request->validate(WebsiteEdge::rules());
        $before = WebsiteEdge::of($website);
        $after = WebsiteEdge::change($website, $data);
        if ($after === $before) {
            return response()->json(['maintenance' => WebsiteEdge::forApi($website), 'job' => null]);
        }
        $website->update(['edge' => $after]);
        Audit::record($request, 'Changed maintenance mode', $website->name.': '.self::summary($before['maintenance'], $after['maintenance']), $website->customer_id);
        // The panel adds the current value each time that it sends the job (AgentClient).
        $job = $this->jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
        ], $after['maintenance']['enabled'] ? 'Set maintenance mode' : 'Turn off maintenance mode', $website);

        return response()->json(['maintenance' => WebsiteEdge::forApi($website->refresh()), 'job' => new JobResource($job)], 202);
    }

    /**
     * The maintenance page that the visitors see, with the brand and the message of the website.
     * A request with a message shows the page with that message, for the preview of the form.
     */
    public function page(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $website->loadMissing('customer');
        $data = $request->validate(['message' => ['sometimes', 'nullable', 'string', Input::rule('edgePageMessage')]]);
        if (! array_key_exists('message', $data)) {
            return response()->json(['html' => EdgePages::maintenancePage($website)]);
        }

        return response()->json(['html' => EdgePages::render('maintenance', $website->customer, [], trim((string) $data['message']) ?: null)]);
    }

    /**
     * The parts that changed, for the audit log. The log does not have the addresses.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function summary(array $before, array $after): string
    {
        $parts = [];
        if ($before['enabled'] !== $after['enabled']) {
            $parts[] = $after['enabled'] ? 'on' : 'off';
        }
        if ($before['allow'] !== $after['allow']) {
            $parts[] = count($after['allow']).' allowed addresses';
        }
        if ($before['message'] !== $after['message']) {
            $parts[] = $after['message'] === null ? 'message of the brand' : 'own message';
        }

        return implode('; ', $parts);
    }
}
