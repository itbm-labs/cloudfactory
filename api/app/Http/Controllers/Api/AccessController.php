<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\WebsiteAccess;
use App\Services\WebsiteEdge;
use App\Services\WebsiteStatic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The panel-only mode of a website (App\Services\WebsiteAccess). The panel saves a change at once,
 * and the agent applies it to the edge route. The container of the website does not restart.
 */
class AccessController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(['access' => WebsiteAccess::forApi($website)]);
    }

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        $data = $request->validate(['panelOnly' => ['required', 'boolean']]);
        $panelOnly = (bool) $data['panelOnly'];
        if (WebsiteAccess::of($website)['panelOnly'] === $panelOnly) {
            return response()->json(['access' => WebsiteAccess::forApi($website), 'job' => null]);
        }
        abort_if($panelOnly && WebsiteStatic::of($website)['serving'], 409, 'The visitors get the static copy of this website. Serve WordPress first.');
        $job = $this->save($website, WebsiteAccess::change($website, $panelOnly), $panelOnly ? 'Allow only panel users' : 'Allow all visitors');
        Audit::record($request, 'Changed website access', $website->name.': '.($panelOnly ? 'panel users only' : 'all visitors'), $website->customer_id);

        return response()->json(['access' => WebsiteAccess::forApi($website->refresh()), 'job' => new JobResource($job)], 202);
    }

    /** Makes a new key: each user must open the website from the panel again. */
    public function signOut(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        abort_unless(WebsiteAccess::signsIn($website), 409, 'All visitors can open this website.');
        $job = $this->save($website, WebsiteAccess::withNewKey($website), 'Sign out all users of the website');
        Audit::record($request, 'Signed out all users of the panel-only website', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * The address that signs the user in to the panel-only website, or to WordPress behind the
     * static copy, with a one-time ticket. The web panel sends the browser there at once.
     */
    public function ticket(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        abort_unless(WebsiteAccess::signsIn($website), 409, 'All visitors can open this website.');
        $data = $request->validate(['to' => ['sometimes', 'nullable', 'string', 'max:2048']]);
        Audit::record($request, 'Opened panel-only website', $website->name, $website->customer_id);

        return response()->json(['url' => WebsiteAccess::ticket($website, $request->user(), $data['to'] ?? null)]);
    }

    /** The website of a change, or an error when the website cannot be panel-only. */
    private function refuseChange(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
        abort_unless($website->isPublic(), 409, 'Only a website with domains can be for panel users only. A '.Website::KIND_NAMES[$website->kind].' gets no requests from the internet.');

        return $website;
    }

    /**
     * Saves the panel-only mode, and sends the job that applies it. The panel adds the current value
     * each time that it sends the job (AgentClient).
     *
     * @param  array{panelOnly: bool, key: ?string}  $access
     */
    private function save(Website $website, array $access, string $title): AgentJob
    {
        $edge = WebsiteEdge::of($website);
        $edge['access'] = $access;
        $website->update(['edge' => $edge]);

        return $this->jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
        ], $title, $website);
    }
}
